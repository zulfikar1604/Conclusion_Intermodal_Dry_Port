/**
 * Conclusion Intermodal Dry Port (CIDP) 35 Ha
 * Modular Real-Life Terminal Kinematics & Road-Graph Motion Engine
 *
 * - Directed & bidirectional terminal road-graph mapped to 3D world meters
 * - A* shortest path + rounded corner-fillet THREE.CurvePath (uniform arc-length)
 * - Frame-rate independent (deltaTime) acceleration, braking, steering & wheel spin
 * - Headway spacing (anti-overlap queuing) on gate & internal apron lanes
 * - Persistent multi-truck fleet manager & equipment kinematic state machines
 */
(function (global) {
    'use strict';

    const DEFAULT_MAX_DT = 0.05;
    const SVG_TO_WORLD_X = 340 / 1200;
    const SVG_TO_WORLD_Z = 215 / 760;

    function svgTo3D(svgX, svgY) {
        return {
            x: (svgX - 600) * SVG_TO_WORLD_X,
            z: (svgY - 380) * SVG_TO_WORLD_Z
        };
    }

    function worldToSvg(wx, wz) {
        return {
            x: (wx / SVG_TO_WORLD_X) + 600,
            y: (wz / SVG_TO_WORLD_Z) + 380
        };
    }

    function wrapAngle(rad) {
        let a = rad;
        while (a > Math.PI) a -= Math.PI * 2;
        while (a < -Math.PI) a += Math.PI * 2;
        return a;
    }

    function dampAngle(current, target, rate, dt) {
        const diff = wrapAngle(target - current);
        if (Math.abs(diff) < 0.002) return target;
        const step = diff * (1 - Math.exp(-rate * dt));
        return wrapAngle(current + step);
    }

    function headingFromVector(dx, dz) {
        return -Math.atan2(dz, dx);
    }

    // =========================================================================
    // 1. TERMINAL ROAD NETWORK GRAPH (A* + SMOOTH CORNER-FILLET CURVE BUILDER)
    // =========================================================================
    class TerminalRoadGraph {
        constructor(gateLanes) {
            this.nodes = new Map();
            this.adj = new Map();
            this.curveCache = new Map();
            this.buildGraph(Array.isArray(gateLanes) ? gateLanes : []);
        }

        addNode(id, svgX, svgY, tags) {
            const p3d = svgTo3D(svgX, svgY);
            this.nodes.set(id, {
                id,
                svgX,
                svgY,
                x: p3d.x,
                z: p3d.z,
                tags: new Set(Array.isArray(tags) ? tags : [])
            });
            if (!this.adj.has(id)) this.adj.set(id, []);
        }

        addEdge(fromId, toId, bidirectional = true, opts = {}) {
            const a = this.nodes.get(fromId);
            const b = this.nodes.get(toId);
            if (!a || !b) return;
            const dist = Math.hypot(b.x - a.x, b.z - a.z);
            const weight = dist * (opts.costScale || 1.0);
            const allow = opts.allow || null; // null = road vehicles; ['FORKLIFT'] = interior
            this.adj.get(fromId).push({ to: toId, dist, weight, allow });
            if (bidirectional) {
                this.adj.get(toId).push({ to: fromId, dist, weight, allow });
            }
        }

        connectChain(ids, bidirectional = true, opts = {}) {
            for (let i = 0; i < ids.length - 1; i++) {
                this.addEdge(ids[i], ids[i + 1], bidirectional, opts);
            }
        }

        buildGraph(gateLanes) {
            // A. External Northern Highway Approach & Exit
            this.addNode('HWY_W', 320, -214, ['road']);
            this.addNode('HWY_IN', 735, -214, ['road', 'gate']);
            this.addNode('HWY_OUT', 938, -214, ['road', 'gate']);
            this.addNode('HWY_E', 1120, -214, ['road']);
            this.connectChain(['HWY_W', 'HWY_IN', 'HWY_OUT', 'HWY_E'], true);

            // B. Southern Gate Collectors & HQ Buffer Spine
            this.addNode('HQ_NORTH', 355, -58, ['road']);
            this.addNode('HQ_BUF', 355, -20, ['road']);
            this.addNode('BUF_IN', 735, -20, ['road']);
            this.addNode('BUF_OUT', 938, -20, ['road']);
            this.addNode('GATE_COL_IN', 735, 26, ['road', 'gate']);
            this.addNode('GATE_COL_OUT', 938, 26, ['road', 'gate']);
            this.addNode('BUF_STAGE', 1055, 26, ['road']);

            this.addEdge('HQ_NORTH', 'HQ_BUF', true);
            this.connectChain(['HQ_BUF', 'BUF_IN', 'BUF_OUT'], true);
            this.addEdge('GATE_COL_IN', 'GATE_COL_OUT', true, { costScale: 1.4 });
            this.addEdge('GATE_COL_OUT', 'BUF_STAGE', true);

            // C. Dynamic 10-Lane Gate Plaza Nodes (6 IN + 4 OUT)
            const defaultInLanes = [658, 692, 725, 759, 792, 826].map((x, i) => ({
                code: `IN-0${i + 1}`, direction: 'IN', svg_x: x, svg_y: -58
            }));
            const defaultOutLanes = [893, 926, 960, 994].map((x, i) => ({
                code: `OUT-0${i + 1}`, direction: 'OUT', svg_x: x, svg_y: -58
            }));
            const lanes = gateLanes.length > 0 ? gateLanes : defaultInLanes.concat(defaultOutLanes);

            lanes.forEach(lane => {
                const code = String(lane.code || '').toUpperCase();
                const x = Number(lane.svg_x);
                const y = Number(lane.svg_y || -58);
                if (!code || !Number.isFinite(x)) return;

                if (lane.direction === 'IN') {
                    this.addNode(`PRE_${code}`, x, -158, ['road', 'gate']);
                    this.addNode(`WAIT_${code}`, x, -112, ['road', 'gate']);
                    this.addNode(`SCAN_${code}`, x, y - 4, ['road', 'gate']);
                    this.addNode(`EXIT_${code}`, x, 26, ['road', 'gate']);

                    this.addEdge('HWY_IN', `PRE_${code}`, true);
                    this.addEdge(`PRE_${code}`, `WAIT_${code}`, false);
                    this.addEdge(`WAIT_${code}`, `SCAN_${code}`, false);
                    this.addEdge(`SCAN_${code}`, `EXIT_${code}`, false);
                    this.addEdge(`EXIT_${code}`, 'GATE_COL_IN', false);
                    this.addEdge(`EXIT_${code}`, 'BUF_IN', false, { costScale: 1.5 });
                } else {
                    this.addNode(`Q2_${code}`, x, 72, ['road', 'gate']);
                    this.addNode(`APP_${code}`, x, 26, ['road', 'gate']);
                    this.addNode(`HOLD_${code}`, x, -16, ['road', 'gate']);
                    this.addNode(`SCAN_${code}`, x, y - 34, ['road', 'gate']);
                    this.addNode(`OUT_${code}`, x, -158, ['road', 'gate']);

                    this.addEdge('GATE_COL_OUT', `Q2_${code}`, true, { costScale: 1.2 });
                    this.addEdge(`Q2_${code}`, `APP_${code}`, true, { costScale: 1.15 });
                    this.addEdge('GATE_COL_OUT', `APP_${code}`, true, { costScale: 1.2 });
                    this.addEdge(`APP_${code}`, `HOLD_${code}`, true, { costScale: 1.15 });
                    this.addEdge(`HOLD_${code}`, `SCAN_${code}`, false);
                    this.addEdge(`SCAN_${code}`, `OUT_${code}`, false);
                    this.addEdge(`OUT_${code}`, 'HWY_OUT', true);
                }
            });

            // D. Loop Road North (y = 120)
            this.addNode('N_W', 176, 120, ['road']);
            this.addNode('N_A', 270, 120, ['road']);
            this.addNode('N_355', 355, 120, ['road']);
            this.addNode('N_380', 380, 120, ['road']);
            this.addNode('N_B', 490, 120, ['road']);
            this.addNode('N_C', 600, 120, ['road']);
            this.addNode('N_735', 735, 120, ['road']);
            this.addNode('N_REEF', 770, 120, ['road']);
            this.addNode('N_888', 888, 120, ['road']);
            this.addNode('N_938', 938, 120, ['road']);
            this.addNode('N_EMP', 1005, 120, ['road']);
            this.addNode('N_E', 1110, 120, ['road']);
            this.connectChain([
                'N_W', 'N_A', 'N_355', 'N_380', 'N_B', 'N_C',
                'N_735', 'N_REEF', 'N_888', 'N_938', 'N_EMP', 'N_E'
            ], true);

            // Collectors from Gate Plaza to Loop Road North
            this.addEdge('HQ_BUF', 'N_355', true);
            this.addEdge('GATE_COL_IN', 'N_735', true);
            this.addEdge('N_938', 'GATE_COL_OUT', true);
            this.addEdge('BUF_STAGE', 'N_EMP', true, { costScale: 1.6 });

            // E. Middle Cross Road (y = 380)
            this.addNode('M_W', 176, 380, ['road']);
            this.addNode('M_A', 270, 380, ['road']);
            this.addNode('M_380', 380, 380, ['road']);
            this.addNode('M_B', 490, 380, ['road']);
            this.addNode('M_C', 600, 380, ['road']);
            this.addNode('M_E', 770, 380, ['road']);
            this.addNode('M_888', 888, 380, ['road']);
            this.addNode('M_EMP', 1005, 380, ['road']);
            this.addNode('M_EAST', 1110, 380, ['road']);
            this.connectChain([
                'M_W', 'M_A', 'M_380', 'M_B', 'M_C', 'M_E', 'M_888', 'M_EMP', 'M_EAST'
            ], true);

            // F. Yard Block RTG Truck Aprons (parallel portal truck lanes!)
            // Blocks A & B south portal apron at y = 315.75
            this.addNode('APRON_A_W', 176, 315.75, ['road', 'apron']);
            this.addNode('APRON_A_B1', 219, 315.75, ['road', 'apron']);
            this.addNode('APRON_A_B2', 270, 315.75, ['road', 'apron']);
            this.addNode('APRON_A_B3', 321, 315.75, ['road', 'apron']);
            this.addNode('APRON_AB_380', 380, 315.75, ['road', 'apron']);
            this.addNode('APRON_B_B1', 439, 315.75, ['road', 'apron']);
            this.addNode('APRON_B_B2', 490, 315.75, ['road', 'apron']);
            this.addNode('APRON_B_B3', 541, 315.75, ['road', 'apron']);
            this.addNode('APRON_B_E', 600, 315.75, ['road', 'apron']);
            this.connectChain([
                'APRON_A_W', 'APRON_A_B1', 'APRON_A_B2', 'APRON_A_B3', 'APRON_AB_380',
                'APRON_B_B1', 'APRON_B_B2', 'APRON_B_B3', 'APRON_B_E'
            ], true);

            // Blocks C & D north portal apron at y = 404.25
            this.addNode('APRON_C_W', 176, 404.25, ['road', 'apron']);
            this.addNode('APRON_C_B1', 219, 404.25, ['road', 'apron']);
            this.addNode('APRON_C_B2', 270, 404.25, ['road', 'apron']);
            this.addNode('APRON_C_B3', 321, 404.25, ['road', 'apron']);
            this.addNode('APRON_CD_380', 380, 404.25, ['road', 'apron']);
            this.addNode('APRON_D_B1', 439, 404.25, ['road', 'apron']);
            this.addNode('APRON_D_B2', 490, 404.25, ['road', 'apron']);
            this.addNode('APRON_D_B3', 541, 404.25, ['road', 'apron']);
            this.addNode('APRON_D_E', 600, 404.25, ['road', 'apron']);
            this.connectChain([
                'APRON_C_W', 'APRON_C_B1', 'APRON_C_B2', 'APRON_C_B3', 'APRON_CD_380',
                'APRON_D_B1', 'APRON_D_B2', 'APRON_D_B3', 'APRON_D_E'
            ], true);

            // G. Rail Apron & Loop Road South
            this.addNode('RAIL_WAIT_W', 325, 465, ['road', 'rail']);
            this.addNode('RAIL_WAIT_380', 380, 505, ['road', 'rail']);
            this.addNode('RAIL_WAIT_630', 630, 505, ['road', 'rail']);
            this.addNode('R_325', 325, 597.5, ['road', 'rail']);
            this.addNode('R_380', 380, 597.5, ['road', 'rail']);
            this.addNode('R_490', 490, 597.5, ['road', 'rail']);
            this.addNode('R_600', 600, 597.5, ['road', 'rail']);
            this.addNode('R_630', 630, 597.5, ['road', 'rail']);
            this.connectChain(['R_325', 'R_380', 'R_490', 'R_600', 'R_630'], true);

            this.addNode('S_W', 176, 660, ['road']);
            this.addNode('S_380', 380, 660, ['road']);
            this.addNode('S_C', 600, 660, ['road']);
            this.addNode('S_888', 888, 660, ['road']);
            this.addNode('S_EAST', 1110, 660, ['road']);
            this.connectChain(['S_W', 'S_380', 'S_C', 'S_888', 'S_EAST'], true);

            // H. CFS Dock Ramp Apron (x = 176) & Interior Forklift Aisles
            this.addNode('CFS_RAMP_D1', 176, 244, ['road', 'cfs']);
            this.addNode('CFS_RAMP_D2', 176, 278, ['road', 'cfs']);
            this.addNode('CFS_RAMP_D3', 176, 311, ['road', 'cfs']);
            this.addNode('CFS_RAMP_D4', 176, 345, ['road', 'cfs']);
            this.addNode('CFS_RAMP_D5', 176, 378, ['road', 'cfs']);
            this.connectChain([
                'N_W', 'CFS_RAMP_D1', 'CFS_RAMP_D2', 'CFS_RAMP_D3', 'APRON_A_W',
                'CFS_RAMP_D4', 'CFS_RAMP_D5', 'M_W', 'APRON_C_W', 'S_W'
            ], true);

            // CFS interior floor lanes (Forklift safety paths)
            this.addNode('CFS_IN_SCALE', 117, 234, ['cfs_floor']);
            this.addNode('CFS_IN_N', 117, 265, ['cfs_floor']);
            this.addNode('CFS_IN_MID', 117, 308, ['cfs_floor']);
            this.addNode('CFS_IN_S', 117, 355, ['cfs_floor']);
            this.addNode('CFS_RACK_N', 92, 265, ['cfs_floor']);
            this.addNode('CFS_RACK_MID', 92, 308, ['cfs_floor']);
            this.addNode('CFS_RACK_S', 92, 355, ['cfs_floor']);
            this.addNode('CFS_DOOR_1', 142, 244, ['cfs_floor']);
            this.addNode('CFS_DOOR_3', 142, 308, ['cfs_floor']);
            this.addNode('CFS_DOOR_5', 142, 372, ['cfs_floor']);

            this.connectChain(['CFS_IN_SCALE', 'CFS_IN_N', 'CFS_IN_MID', 'CFS_IN_S'], true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_N', 'CFS_RACK_N', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_MID', 'CFS_RACK_MID', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_S', 'CFS_RACK_S', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_SCALE', 'CFS_DOOR_1', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_MID', 'CFS_DOOR_3', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_IN_S', 'CFS_DOOR_5', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_DOOR_1', 'CFS_RAMP_D1', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_DOOR_3', 'CFS_RAMP_D3', true, { allow: ['FORKLIFT'] });
            this.addEdge('CFS_DOOR_5', 'CFS_RAMP_D5', true, { allow: ['FORKLIFT'] });

            // I. North-South Avenues between Yard Blocks
            // Ave 380 (between Blok A/C & Blok B/D)
            this.connectChain([
                'N_380', 'APRON_AB_380', 'M_380', 'APRON_CD_380', 'RAIL_WAIT_380', 'R_380', 'S_380'
            ], true);
            this.addEdge('RAIL_WAIT_W', 'R_325', true);
            this.addEdge('RAIL_WAIT_W', 'RAIL_WAIT_380', true, { costScale: 1.5 });
            this.addEdge('RAIL_WAIT_630', 'R_630', true);

            // Center Ave 600 (between Blok B/D & Reefer/E)
            this.addNode('C_REEF_W', 600, 240, ['road', 'apron']);
            this.addNode('C_E_W', 600, 470, ['road', 'apron']);
            this.connectChain([
                'N_C', 'C_REEF_W', 'APRON_B_E', 'M_C', 'APRON_D_E', 'C_E_W', 'R_600', 'S_C'
            ], true);

            // Ave 888 (between Reefer/E & Empty)
            this.addNode('G_REEF_E', 888, 250, ['road', 'apron']);
            this.addNode('G_BEHANDLE', 888, 470, ['road', 'apron']);
            this.connectChain(['N_888', 'G_REEF_E', 'M_888', 'G_BEHANDLE', 'S_888'], true);

            // East Perimeter 1110
            this.addNode('E_EMP_E', 1110, 250, ['road']);
            this.connectChain(['N_E', 'E_EMP_E', 'M_EAST', 'S_EAST'], true);

            // Non-RTG Block Apron Approach Pads (keep vehicles off racks/stacks)
            this.addNode('APRON_REEF_N', 770, 148, ['road', 'apron']);
            this.addNode('APRON_E_N', 770, 392, ['road', 'apron']);
            this.addNode('APRON_EMPTY_N', 1005, 148, ['road', 'apron']);
            this.addEdge('N_REEF', 'APRON_REEF_N', true);
            this.addEdge('M_E', 'APRON_E_N', true);
            this.addEdge('N_EMP', 'APRON_EMPTY_N', true);
        }

        findNearestNode(svgX, svgY, tagFilter = null, excludeFloor = true) {
            let best = null;
            let bestD = Infinity;
            this.nodes.forEach(n => {
                if (excludeFloor && n.tags.has('cfs_floor')) return;
                if (tagFilter && !n.tags.has(tagFilter)) return;
                const d = Math.hypot(n.svgX - svgX, n.svgY - svgY);
                if (d < bestD) {
                    bestD = d;
                    best = n;
                }
            });
            return best;
        }

        findPathNodes(startId, goalId, vehicleKind = 'TRUCK') {
            if (!this.nodes.has(startId) || !this.nodes.has(goalId)) return null;
            if (startId === goalId) return [this.nodes.get(startId)];

            const gGoal = this.nodes.get(goalId);
            const isExitGoal = /^(SCAN_OUT-|OUT_OUT-|HWY_)/.test(goalId);
            const isExternalStart = /^(HWY_|PRE_IN-|WAIT_IN-|SCAN_IN-|SCAN_OUT-|OUT_OUT-)/.test(startId);
            const open = new Set([startId]);
            const cameFrom = new Map();
            const gScore = new Map([[startId, 0]]);
            const fScore = new Map([[startId, Math.hypot(gGoal.x - this.nodes.get(startId).x, gGoal.z - this.nodes.get(startId).z)]]);

            while (open.size > 0) {
                let currId = null;
                let bestF = Infinity;
                open.forEach(id => {
                    const f = fScore.has(id) ? fScore.get(id) : Infinity;
                    if (f < bestF) {
                        bestF = f;
                        currId = id;
                    }
                });
                if (currId === null) break;
                if (currId === goalId) {
                    const out = [];
                    let c = currId;
                    while (c) {
                        out.unshift(this.nodes.get(c));
                        c = cameFrom.get(c);
                    }
                    return out;
                }
                open.delete(currId);
                const edges = this.adj.get(currId) || [];
                const baseG = gScore.get(currId) || 0;
                for (let i = 0; i < edges.length; i++) {
                    const e = edges[i];
                    if (e.allow && !e.allow.includes(vehicleKind)) continue;
                    // Larang truk internal terminal keluar lewat gerbang/jalan raya lalu mutar masuk lagi saat hanya menuju antrean HOLD_OUT atau pindah blok!
                    if (!isExitGoal && !isExternalStart && /^(SCAN_OUT-|OUT_OUT-|HWY_|PRE_IN-|WAIT_IN-)/.test(e.to)) continue;
                    const tentative = baseG + e.weight;
                    if (tentative < (gScore.has(e.to) ? gScore.get(e.to) : Infinity)) {
                        cameFrom.set(e.to, currId);
                        gScore.set(e.to, tentative);
                        const nb = this.nodes.get(e.to);
                        fScore.set(e.to, tentative + Math.hypot(gGoal.x - nb.x, gGoal.z - nb.z));
                        open.add(e.to);
                    }
                }
            }
            return null;
        }

        resolvePointPath(fromSvg, toSvgOrNodeId, vehicleKind = 'TRUCK', filletRadiusM = 6.2) {
            const allowFloor = (vehicleKind === 'FORKLIFT');
            const startWorld = svgTo3D(fromSvg.x, fromSvg.y);

            let goalId = typeof toSvgOrNodeId === 'string' && this.nodes.has(toSvgOrNodeId)
                ? toSvgOrNodeId
                : null;
            let finalSvg = null;

            if (goalId) {
                const gn = this.nodes.get(goalId);
                finalSvg = { x: gn.svgX, y: gn.svgY };
            } else if (toSvgOrNodeId && typeof toSvgOrNodeId.x === 'number') {
                finalSvg = toSvgOrNodeId;
                const nearestGoal = this.findNearestNode(finalSvg.x, finalSvg.y, null, !allowFloor);
                goalId = nearestGoal ? nearestGoal.id : null;
            }

            const startNode = this.findNearestNode(fromSvg.x, fromSvg.y, null, !allowFloor);
            const points3D = [new THREE.Vector3(startWorld.x, 0, startWorld.z)];

            if (startNode && goalId) {
                const graphNodes = this.findPathNodes(startNode.id, goalId, vehicleKind);
                if (graphNodes && graphNodes.length > 0) {
                    // Only prepend startNode if we are more than 1.5m from it and it isn't backtracking past segment 0->1
                    for (let i = 0; i < graphNodes.length; i++) {
                        const gn = graphNodes[i];
                        if (i === 0 && graphNodes.length >= 2) {
                            const next = graphNodes[1];
                            const vSegX = next.x - gn.x;
                            const vSegZ = next.z - gn.z;
                            const vToStartX = startWorld.x - gn.x;
                            const vToStartZ = startWorld.z - gn.z;
                            const proj = vSegX * vToStartX + vSegZ * vToStartZ;
                            const segLenSq = vSegX * vSegX + vSegZ * vSegZ;
                            // Already partway down first segment: join next node smoothly
                            if (proj > 0.25 && proj < segLenSq) continue;
                        }
                        points3D.push(new THREE.Vector3(gn.x, 0, gn.z));
                    }
                }
            }

            if (finalSvg) {
                const fw = svgTo3D(finalSvg.x, finalSvg.y);
                points3D.push(new THREE.Vector3(fw.x, 0, fw.z));
            }

            return buildFilletCurvePath(points3D, filletRadiusM);
        }
    }

    // Remove consecutive duplicate / collinear interior points then add smooth corner fillets
    function buildFilletCurvePath(rawPoints, filletRadiusM = 6.2) {
        if (typeof THREE === 'undefined' || !Array.isArray(rawPoints) || rawPoints.length < 2) {
            return { curvePath: null, totalLength: 0, endPoint: rawPoints?.[0] || { x: 0, z: 0 } };
        }

        // 1. Deduplicate near-identical consecutive points (< 0.45m)
        const dedup = [rawPoints[0].clone()];
        for (let i = 1; i < rawPoints.length; i++) {
            if (rawPoints[i].distanceTo(dedup[dedup.length - 1]) >= 0.45) {
                dedup.push(rawPoints[i].clone());
            }
        }
        if (dedup.length < 2) {
            return { curvePath: null, totalLength: 0, endPoint: dedup[0] };
        }

        // 2. Collapse redundant collinear interior vertices
        const clean = [dedup[0]];
        for (let i = 1; i < dedup.length - 1; i++) {
            const a = clean[clean.length - 1];
            const b = dedup[i];
            const c = dedup[i + 1];
            const d1 = b.clone().sub(a).normalize();
            const d2 = c.clone().sub(b).normalize();
            if (d1.dot(d2) < 0.996) {
                clean.push(b);
            }
        }
        clean.push(dedup[dedup.length - 1]);

        const curvePath = new THREE.CurvePath();
        if (clean.length === 2) {
            if (clean[0].distanceTo(clean[1]) >= 0.15) {
                curvePath.add(new THREE.LineCurve3(clean[0], clean[1]));
            }
            const totalLength = curvePath.curves.length ? curvePath.getLength() : 0;
            return { curvePath, totalLength, endPoint: clean[clean.length - 1] };
        }

        let cursor = clean[0].clone();
        for (let i = 1; i < clean.length - 1; i++) {
            const prev = clean[i - 1];
            const corner = clean[i];
            const next = clean[i + 1];

            const inVec = corner.clone().sub(prev);
            const outVec = next.clone().sub(corner);
            const lenIn = inVec.length();
            const lenOut = outVec.length();
            if (lenIn < 0.3 || lenOut < 0.3) continue;

            const dirIn = inVec.multiplyScalar(1 / lenIn);
            const dirOut = outVec.multiplyScalar(1 / lenOut);
            const dot = dirIn.dot(dirOut);

            // Hairpin reversal (> 150 deg bend): tiny trim to prevent loop overshoot
            const maxFrac = (dot < -0.5) ? 0.25 : 0.44;
            const r = Math.min(filletRadiusM, lenIn * maxFrac, lenOut * maxFrac);

            const enterPt = corner.clone().addScaledVector(dirIn, -r);
            const exitPt = corner.clone().addScaledVector(dirOut, r);

            if (cursor.distanceTo(enterPt) >= 0.15) {
                curvePath.add(new THREE.LineCurve3(cursor, enterPt));
            }
            if (enterPt.distanceTo(exitPt) >= 0.15) {
                curvePath.add(new THREE.QuadraticBezierCurve3(enterPt, corner.clone(), exitPt));
                cursor = exitPt;
            } else {
                if (cursor.distanceTo(corner) >= 0.15) {
                    curvePath.add(new THREE.LineCurve3(cursor, corner.clone()));
                }
                cursor = corner.clone();
            }
        }

        const lastPt = clean[clean.length - 1];
        if (cursor.distanceTo(lastPt) >= 0.15) {
            curvePath.add(new THREE.LineCurve3(cursor, lastPt));
        }

        if (curvePath.curves.length === 0) {
            return { curvePath: null, totalLength: 0, endPoint: lastPt };
        }
        return { curvePath, totalLength: curvePath.getLength(), endPoint: lastPt };
    }

    // Evaluate a curve object safely with world point + heading
    function sampleBuiltCurve(built, u) {
        if (!built || !built.curvePath || built.totalLength <= 0.05) {
            const ep = built ? built.endPoint : { x: 0, z: 0 };
            return { x: ep.x, z: ep.z, heading: 0, tangentX: 1, tangentZ: 0 };
        }
        const uc = Math.max(0, Math.min(1, u));
        const pt = built.curvePath.getPointAt(uc);
        const tan = built.curvePath.getTangentAt(uc);
        const lenXZ = Math.hypot(tan.x, tan.z);
        const h = lenXZ > 1e-4 ? headingFromVector(tan.x, tan.z) : 0;
        return { x: pt.x, z: pt.z, heading: h, tangentX: tan.x, tangentZ: tan.z };
    }

    // =========================================================================
    // 2. DELTA-TIME VEHICLE FOLLOWER & HEADWAY SPACING
    // =========================================================================
    class KinematicMover {
        constructor(opts = {}) {
            this.id = opts.id || 'unit';
            this.kind = opts.kind || 'TRUCK';
            this.x = opts.x || 0;
            this.z = opts.z || 0;
            this.heading = opts.heading || 0;
            this.speed = 0;
            this.maxSpeed = opts.maxSpeed || 13.5; // m/s (~48 km/h fast visual sim)
            this.accel = opts.accel || 6.5;       // m/s^2
            this.decel = opts.decel || 9.0;       // m/s^2
            this.wheelRadius = opts.wheelRadius || 0.55;
            this.filletRadius = opts.filletRadius || 6.2;
            this.headway = opts.headway || 18.0;

            this.curveData = null;
            this.traveled = 0;
            this.targetKey = '';
            this.finalHeading = null;
            this.laneTag = '';
            this.onArrive = null;
            this.isMoving = false;
            this.dirX = Math.cos(this.heading);
            this.dirZ = -Math.sin(this.heading);
        }

        setPositionWorld(wx, wz, heading) {
            this.x = wx;
            this.z = wz;
            if (typeof heading === 'number') {
                this.heading = heading;
                this.dirX = Math.cos(heading);
                this.dirZ = -Math.sin(heading);
            }
            this.curveData = null;
            this.traveled = 0;
            this.speed = 0;
            this.isMoving = false;
        }

        driveAlongSvgPath(graph, targetOrNodeId, opts = {}) {
            const targetKey = typeof targetOrNodeId === 'string'
                ? targetOrNodeId
                : `${Math.round(targetOrNodeId.x)}_${Math.round(targetOrNodeId.y)}`;

            const distToCurrTarget = (typeof targetOrNodeId === 'object' && targetOrNodeId)
                ? Math.hypot(svgTo3D(targetOrNodeId.x, targetOrNodeId.y).x - this.x, svgTo3D(targetOrNodeId.x, targetOrNodeId.y).z - this.z)
                : Infinity;

            if (this.curveData && this.targetKey === targetKey) {
                if (opts.finalHeading !== undefined) this.finalHeading = opts.finalHeading;
                if (opts.onArrive) this.onArrive = opts.onArrive;
                return false;
            }
            if (!this.curveData && distToCurrTarget < 0.75) {
                if (typeof opts.finalHeading === 'number') this.finalHeading = opts.finalHeading;
                if (opts.onArrive) {
                    const cb = opts.onArrive;
                    opts.onArrive = null;
                    cb(this);
                }
                return false;
            }

            const fromSvg = worldToSvg(this.x, this.z);
            const fillet = opts.filletRadius !== undefined ? opts.filletRadius : this.filletRadius;
            const built = graph.resolvePointPath(fromSvg, targetOrNodeId, this.kind, fillet);
            if (!built || built.totalLength < 0.45) {
                if (built && built.endPoint) {
                    this.x = built.endPoint.x;
                    this.z = built.endPoint.z;
                }
                this.curveData = null;
                this.traveled = 0;
                this.targetKey = targetKey;
                this.finalHeading = opts.finalHeading !== undefined ? opts.finalHeading : null;
                this.isMoving = false;
                if (opts.onArrive) opts.onArrive(this);
                return false;
            }

            this.curveData = built;
            this.traveled = 0;
            this.targetKey = targetKey;
            this.finalHeading = opts.finalHeading !== undefined ? opts.finalHeading : null;
            this.laneTag = opts.laneTag || '';
            this.onArrive = typeof opts.onArrive === 'function' ? opts.onArrive : null;
            this.isMoving = true;
            return true;
        }

        step(dt, otherMovers = []) {
            if (!this.curveData || this.curveData.totalLength <= 0.05) {
                this.speed = 0;
                this.isMoving = false;
                if (typeof this.finalHeading === 'number') {
                    this.heading = dampAngle(this.heading, this.finalHeading, 6.5, dt);
                    this.dirX = Math.cos(this.heading);
                    this.dirZ = -Math.sin(this.heading);
                }
                return { movedDist: 0, arrived: false };
            }

            const total = this.curveData.totalLength;
            const rem = Math.max(0, total - this.traveled);

            // Check headway gap ahead along forward ray
            let speedCap = this.maxSpeed;
            if (Array.isArray(otherMovers) && otherMovers.length > 0 && this.headway > 0) {
                const fwdX = Math.cos(this.heading);
                const fwdZ = -Math.sin(this.heading);
                for (let i = 0; i < otherMovers.length; i++) {
                    const other = otherMovers[i];
                    if (!other || other.id === this.id) continue;
                    const ox = other.x - this.x;
                    const oz = other.z - this.z;
                    const ahead = ox * fwdX + oz * fwdZ;
                    if (ahead <= 0.5 || ahead > this.headway) continue;
                    const lateral = Math.abs(-ox * fwdZ + oz * fwdX);
                    if (lateral > 3.6) continue;
                    // Same direction or parked inline in front
                    const otherDot = fwdX * Math.cos(other.heading) + fwdZ * (-Math.sin(other.heading));
                    if (otherDot < 0.25 && other.speed > 0.3) continue;
                    const safeRatio = Math.max(0, (ahead - 14.2) / Math.max(1, this.headway - 14.2));
                    speedCap = Math.min(speedCap, other.speed + safeRatio * 5.0);
                }
            }

            // Kinematic braking curve v = sqrt(2 * decel * rem)
            const vBrake = Math.sqrt(2 * this.decel * rem);
            const targetSpeed = Math.min(speedCap, vBrake);

            if (this.speed < targetSpeed) {
                this.speed = Math.min(targetSpeed, this.speed + this.accel * dt);
            } else {
                this.speed = Math.max(targetSpeed, this.speed - this.decel * dt);
            }

            const deltaDist = Math.min(rem, this.speed * dt);
            this.traveled += deltaDist;

            const u = Math.min(1, this.traveled / total);
            const sample = sampleBuiltCurve(this.curveData, u);
            this.x = sample.x;
            this.z = sample.z;

            if (deltaDist > 0.004 || this.speed > 0.15) {
                // Near very end (last 1.8m), blend smoothly into parked finalHeading if specified
                let aimHeading = sample.heading;
                if (typeof this.finalHeading === 'number' && rem < 2.2) {
                    const blend = 1 - (rem / 2.2);
                    aimHeading = wrapAngle(sample.heading + wrapAngle(this.finalHeading - sample.heading) * blend);
                }
                this.heading = dampAngle(this.heading, aimHeading, 9.5, dt);
                this.dirX = Math.cos(this.heading);
                this.dirZ = -Math.sin(this.heading);
            }

            if (rem - deltaDist <= 0.08) {
                const ep = this.curveData.endPoint;
                if (ep) {
                    this.x = ep.x;
                    this.z = ep.z;
                }
                this.curveData = null;
                this.traveled = 0;
                this.speed = 0;
                this.isMoving = false;
                if (this.onArrive) {
                    const cb = this.onArrive;
                    this.onArrive = null;
                    cb(this);
                }
                return { movedDist: deltaDist, arrived: true };
            }

            this.isMoving = this.speed > 0.08;
            return { movedDist: deltaDist, arrived: false };
        }
    }

    // =========================================================================
    // 3. BLOCK / FACILITY -> APRON NODE & SLOT POSE RESOLVER
    // =========================================================================
    const BLOCK_CENTERS_SVG = {
        A: { x: 270, y: 250 },
        B: { x: 490, y: 250 },
        C: { x: 270, y: 470 },
        D: { x: 490, y: 470 },
        REEFER: { x: 770, y: 250 },
        E: { x: 770, y: 470 },
        DG: { x: 790, y: 475 },
        EMPTY: { x: 1005, y: 250 },
        CFS: { x: 145, y: 308 },
        RAIL: { x: 600, y: 597.5 }
    };

    function resolveApronTargetForBlock(blockRaw, bayRaw) {
        const blk = String(blockRaw || 'B').toUpperCase().trim();
        const bay = Math.max(1, parseInt(bayRaw || '1', 10) || 1);
        const bayIdx = ((bay - 1) % 3) + 1;

        if (blk === 'A') return { nodeId: `APRON_A_B${bayIdx}`, heading: 0, slotX: 270 + (bayIdx - 2) * 51, slotY: 250 };
        if (blk === 'B') return { nodeId: `APRON_B_B${bayIdx}`, heading: 0, slotX: 490 + (bayIdx - 2) * 51, slotY: 250 };
        if (blk === 'C') return { nodeId: `APRON_C_B${bayIdx}`, heading: 0, slotX: 270 + (bayIdx - 2) * 51, slotY: 470 };
        if (blk === 'D') return { nodeId: `APRON_D_B${bayIdx}`, heading: 0, slotX: 490 + (bayIdx - 2) * 51, slotY: 470 };
        if (blk === 'REEFER') return { nodeId: 'APRON_REEF_N', heading: -Math.PI / 2, slotX: 770 + (bayIdx - 2) * 51, slotY: 250 };
        if (blk === 'E' || blk === 'DG') return { nodeId: 'APRON_E_N', heading: -Math.PI / 2, slotX: 770 + (bayIdx - 2) * 51, slotY: 470 };
        if (blk === 'EMPTY') return { nodeId: 'APRON_EMPTY_N', heading: -Math.PI / 2, slotX: 1005 + (bayIdx - 2) * 51, slotY: 250 };
        if (blk === 'CFS') return { nodeId: 'CFS_RAMP_D3', heading: Math.PI / 2, slotX: 117, slotY: 308 };
        if (blk === 'RAIL') return { nodeId: 'R_490', heading: 0, slotX: 490, slotY: 597.5 };
        return { nodeId: `APRON_B_B${bayIdx}`, heading: 0, slotX: 490, slotY: 250 };
    }

    // =========================================================================
    // 4. MASTER ENGINE CLASS (ORCHESTRATES MHE, FLEET, TRAINS, AND HANDSHAKES)
    // =========================================================================
    class TwinMotionController {
        constructor(options = {}) {
            this.gateLanes = Array.isArray(options.gateLanes) ? options.gateLanes : [];
            this.graph = new TerminalRoadGraph(this.gateLanes);

            // Movers keyed by sprite key ('truck', 'rs01'..'rs04', 'fl01'..'fl04', 'tt01'..'tt02', 'railQueueLoad', 'railQueueUnload')
            this.movers = new Map();
            // Work-cycle states per equipment (Reach Stacker / Forklift pick-place choreography)
            this.equipJobs = new Map();
            // Persistent fleet trucks keyed by plate/slot key
            this.fleetTrucks = new Map();
            this.fleetGroup = null;
            this.unitsRef = null;
            this.createTruckMeshFn = options.createTruckMeshFn || null;
            this.createContainerMeshFn = options.createContainerMeshFn || null;
            this.getFlowColorFn = options.getFlowColorFn || (() => 0x2563eb);
            this.setContainerColorFn = options.setContainerColorFn || null;
            this.onPulseRing = options.onPulseRing || (() => {});
            this.onUpdateLabel = options.onUpdateLabel || (() => {});

            this.lastFrameMs = 0;
            this.badgeUpdateAccum = 0;
            this.badgeBusyCache = -1;
            this.trainVelocity = { t1: 0, t2: 0 };
        }

        registerSprites(spritesObj, unitsObj, fleetGroup) {
            this.fleetGroup = fleetGroup || this.fleetGroup;
            this.unitsRef = unitsObj || this.unitsRef;
            if (!spritesObj) return;

            Object.keys(spritesObj).forEach(key => {
                if (key.startsWith('rtg')) return; // RTGs are rail-bound gantry engines
                const sp = spritesObj[key];
                const p3d = svgTo3D(sp.currentX, sp.currentY);

                let kind = 'TRUCK';
                let maxSpeed = 22.0;
                let accel = 9.5;
                let decel = 12.5;
                let wheelRadius = 0.55;
                let filletRadius = 6.2;
                let headway = 17.5;

                if (key.startsWith('rs')) {
                    kind = 'RS';
                    maxSpeed = 18.0;
                    accel = 9.5;
                    decel = 12.0;
                    wheelRadius = 0.95;
                    filletRadius = 5.0;
                    headway = 12.0;
                } else if (key.startsWith('fl')) {
                    kind = 'FORKLIFT';
                    maxSpeed = 9.0;
                    accel = 6.5;
                    decel = 10.0;
                    wheelRadius = 0.38;
                    filletRadius = 2.4;
                    headway = 5.5;
                } else if (key.startsWith('tt') || key.startsWith('railQueue')) {
                    kind = 'TT';
                    maxSpeed = 22.0;
                    accel = 10.0;
                    decel = 13.0;
                    wheelRadius = 0.50;
                    filletRadius = 6.0;
                    headway = 16.5;
                }

                const mover = new KinematicMover({
                    id: key,
                    kind,
                    x: p3d.x,
                    z: p3d.z,
                    heading: typeof sp.heading === 'number' ? sp.heading : 0,
                    maxSpeed,
                    accel,
                    decel,
                    wheelRadius,
                    filletRadius,
                    headway
                });
                this.movers.set(key, mover);
            });
        }

        refreshContainerColors() {
            if (this.unitsRef && this.unitsRef.truck && this.unitsRef.truck.cargoContainer && this.unitsRef.truck._colorSpec && this.setContainerColorFn) {
                const cs = this.unitsRef.truck._colorSpec;
                this.setContainerColorFn(this.unitsRef.truck.cargoContainer, this.getFlowColorFn(cs.roleFlow, cs.cargoType, cs.blockKey, cs.meta));
            }
            this.fleetTrucks.forEach(entry => {
                if (!entry || !entry.box || !entry._colorSpec || !this.setContainerColorFn) return;
                const cs = entry._colorSpec;
                this.setContainerColorFn(entry.box, this.getFlowColorFn(cs.roleFlow, cs.cargoType, cs.blockKey, cs.meta));
            });
        }

        // Dispatch a truck/shuttle/RS/FL along smooth road-graph to target SVG coord or Node ID
        commandUnitTo(key, targetOrNodeId, opts = {}) {
            const mover = this.movers.get(key);
            if (!mover) return false;
            return mover.driveAlongSvgPath(this.graph, targetOrNodeId, opts);
        }

        // Real-life Reach Stacker / Forklift pick-and-place work cycle
        triggerEquipmentWorkCycle(key, opts = {}) {
            const mover = this.movers.get(key);
            if (!mover) return;

            const kind = key.startsWith('fl') ? 'FL' : 'RS';
            const dest = opts.targetSvg || { x: 270, y: 250 };
            const isCfs = key === 'fl01' || key === 'fl03' || key === 'fl04';

            const job = {
                key,
                kind,
                phase: 'TRAVEL', // TRAVEL -> ALIGN -> ACTUATE -> RETRACT -> DONE
                timer: 0,
                hasBox: Boolean(opts.hasBox),
                mode: opts.mode || (isCfs ? 'CFS_PALLET' : 'STACK_HANDLE'),
                tier: Math.max(1, Math.min(4, parseInt(opts.tier || '1', 10) || 1)),
                faceHeading: opts.faceHeading !== undefined ? opts.faceHeading : null,
                pulseWorld: opts.pulseWorld || null,
                pulseColor: opts.pulseColor || 0x10b981,
                labelId: opts.labelId || key.toUpperCase(),
                statusLabel: opts.statusLabel || 'MENUJU TITIK KERJA',
                doneLabel: opts.doneLabel || 'STANDBY',
                onActuated: opts.onActuated || null,
                actuatedDone: false
            };

            this.equipJobs.set(key, job);
            this.onUpdateLabel(key, job.labelId, job.statusLabel);
            mover.driveAlongSvgPath(this.graph, opts.nodeId || dest, {
                finalHeading: opts.approachHeading,
                filletRadius: isCfs ? 2.2 : 4.8,
                onArrive: () => {
                    job.phase = 'ALIGN';
                    job.timer = 0;
                    if (typeof job.faceHeading === 'number') {
                        mover.finalHeading = job.faceHeading;
                    } else if (opts.lookAtSvg) {
                        const t3 = svgTo3D(opts.lookAtSvg.x, opts.lookAtSvg.y);
                        mover.finalHeading = headingFromVector(t3.x - mover.x, t3.z - mover.z);
                    }
                }
            });
        }

        // Sync primary truck + queue/transit fleet persistently with zero teleporting
        syncTruckFleet(physical, gateLaneMap, twin3DUnits, sprites, isInitial = false) {
            if (!physical) return;
            const trucks = Array.isArray(physical.trucks) ? physical.trucks : [];
            const recentGateOut = Array.isArray(physical.recent_gate_out) ? physical.recent_gate_out : [];
            const gateObj = physical.gate || {};
            const lanesMap = gateObj.lanes || {};
            const activeOutLanes = Array.isArray(gateObj.active_outbound_lanes) ? gateObj.active_outbound_lanes : [];
            const outboundOpen = (gateObj.outbound_barrier === 'OPEN') || activeOutLanes.length > 0;

            const activeContainersOnTrucks = new Set();
            trucks.forEach(t => {
                if (t && t.container_number) activeContainersOnTrucks.add(String(t.container_number).trim().toUpperCase());
            });

            const isWaitGateOutTruck = (trk) => Boolean(
                trk && (
                    trk.is_waiting_gate_out ||
                    /gate-?out|siap out|selesai/i.test(String(trk.destination || '')) ||
                    String(trk.gate_out_lane || '').trim() !== ''
                )
            );
            if (!this.waitOutAssignByPlate) this.waitOutAssignByPlate = new Map();
            if (!this.waitOutSeq) this.waitOutSeq = 0;
            const outLaneQueueCounts = { 'OUT-01': 0, 'OUT-02': 0, 'OUT-03': 0, 'OUT-04': 0 };
            const inLaneQueueCounts = {};

            // Pre-compute FIFO & sticky outbound lane slots so waiting trucks NEVER cross palang or get bumped backwards!
            const waitingPlatesNow = new Set();
            const waitingTrucksList = [];
            trucks.slice(0, 16).forEach((trk) => {
                if (trk && trk.status === 'at_gate' && isWaitGateOutTruck(trk)) {
                    const pKey = String(trk.license_plate || trk.id || '').trim().toUpperCase();
                    if (!pKey) return;
                    waitingPlatesNow.add(pKey);
                    if (!this.waitOutAssignByPlate.has(pKey)) {
                        this.waitOutAssignByPlate.set(pKey, { seq: ++this.waitOutSeq, lane: '' });
                    }
                    waitingTrucksList.push({ trk, pKey, meta: this.waitOutAssignByPlate.get(pKey) });
                }
            });
            for (const oldP of Array.from(this.waitOutAssignByPlate.keys())) {
                if (!waitingPlatesNow.has(oldP)) {
                    this.waitOutAssignByPlate.delete(oldP);
                }
            }
            waitingTrucksList.sort((a, b) => a.meta.seq - b.meta.seq);
            const waitOutPlanByPlate = new Map();
            waitingTrucksList.forEach(({ trk, pKey, meta }) => {
                let chosenLane = meta.lane;
                if (!chosenLane || outLaneQueueCounts[chosenLane] === undefined) {
                    const jType = String(trk?.job_type || 'drop_off').toLowerCase();
                    const mType = String(trk?.mission_type || '').toLowerCase();
                    const explicit = String(trk?.assigned_out_lane || trk?.gate_out_lane || '').trim().toUpperCase();
                    const isEmptyCh = (jType === 'drop_off' && !trk?.container_number);
                    let prefOrder = isEmptyCh
                        ? ['OUT-03', 'OUT-04', 'OUT-01', 'OUT-02']
                        : ((mType === 'lcl_pickup' || /LCL/i.test(String(trk?.destination || '')))
                            ? ['OUT-02', 'OUT-01', 'OUT-04', 'OUT-03']
                            : ['OUT-01', 'OUT-02', 'OUT-04', 'OUT-03']);
                    if (explicit && outLaneQueueCounts[explicit] !== undefined) {
                        prefOrder = [explicit, ...prefOrder.filter(l => l !== explicit)];
                    }
                    chosenLane = prefOrder[0];
                    let minLoad = outLaneQueueCounts[chosenLane];
                    for (const cand of prefOrder) {
                        if (outLaneQueueCounts[cand] < minLoad) {
                            minLoad = outLaneQueueCounts[cand];
                            chosenLane = cand;
                        }
                    }
                    meta.lane = chosenLane;
                }
                const qPos = outLaneQueueCounts[chosenLane]++;
                // Truk berstatus waiting (at_gate) WAJIB berhenti SEBELUM palang (HOLD / APP / Q2), TIDAK BOLEH melewati palang ke SCAN_OUT sebelum benar-benar rilis Gate-Out!
                const targetNode = (qPos === 0)
                    ? `HOLD_${chosenLane}`
                    : ((qPos === 1) ? `APP_${chosenLane}` : `Q2_${chosenLane}`);
                waitOutPlanByPlate.set(pKey, { outCode: chosenLane, targetNode, outOpen: false, qPos });
            });

            const allocateWaitOutSlot = (trk) => {
                const pKey = String(trk?.license_plate || trk?.id || '').trim().toUpperCase();
                if (pKey && waitOutPlanByPlate.has(pKey)) {
                    return waitOutPlanByPlate.get(pKey);
                }
                return { outCode: 'OUT-03', targetNode: 'HOLD_OUT-03', outOpen: false, qPos: 0 };
            };
            const isPickupMissionTruck = (trk) => {
                if (!trk) return false;
                const jT = String(trk.job_type || 'drop_off').toLowerCase();
                const mT = String(trk.mission_type || '').toLowerCase();
                return (jT === 'pick_up' || jT === 'pickup') && mT !== 'lcl_pickup';
            };
            const truckCarriesContainerNow = (trk) => {
                if (!trk) return false;
                const hasCtr = Boolean(String(trk.container_number || '').trim());
                if (isPickupMissionTruck(trk)) {
                    // Truk penjemput masuk sebagai sasis kosong & baru mengangkut kontainer setelah Lift-On selesai (saat menuju/mengantre Gate-Out)
                    return isWaitGateOutTruck(trk) && hasCtr;
                }
                return hasCtr;
            };
            const resolveWaitOutLane = (trk, fallbackIdx = 0) => {
                const explicit = String(trk?.assigned_out_lane || trk?.gate_out_lane || '').trim().toUpperCase();
                if (explicit && explicit.startsWith('OUT-')) return explicit;
                const jType = String(trk?.job_type || 'drop_off').toLowerCase();
                const mType = String(trk?.mission_type || '').toLowerCase();
                if (mType === 'lcl_pickup' || /LCL/i.test(String(trk?.destination || ''))) return 'OUT-02';
                if (jType === 'drop_off' && !trk?.container_number) return ['OUT-03', 'OUT-04', 'OUT-01', 'OUT-02'][fallbackIdx % 4];
                return `OUT-0${(fallbackIdx % 4) + 1}`;
            };
            const nearestOutLaneByWorldX = (wx) => {
                let bestCode = 'OUT-03';
                let bestDist = Infinity;
                ['OUT-01', 'OUT-02', 'OUT-03', 'OUT-04'].forEach(code => {
                    const gn = this.graph.nodes.get(`HOLD_${code}`);
                    if (!gn) return;
                    const d = Math.abs(gn.x - wx);
                    if (d < bestDist) {
                        bestDist = d;
                        bestCode = code;
                    }
                });
                return bestCode;
            };
            const resolveOutExitSteps = (goLane, moverObj) => {
                const scanGn = this.graph.nodes.get(`SCAN_${goLane}`);
                const holdGn = this.graph.nodes.get(`HOLD_${goLane}`);
                if (moverObj && scanGn && moverObj.z <= scanGn.z + 2) {
                    return [`OUT_${goLane}`, 'HWY_OUT', 'HWY_E'];
                }
                if (moverObj && holdGn && moverObj.z <= holdGn.z + 3) {
                    return [`SCAN_${goLane}`, `OUT_${goLane}`, 'HWY_OUT', 'HWY_E'];
                }
                return [`HOLD_${goLane}`, `SCAN_${goLane}`, `OUT_${goLane}`, 'HWY_OUT', 'HWY_E'];
            };

            if (!this.animatedGateOutKeys) this.animatedGateOutKeys = new Set();
            if (!this.lastKnownTruckPos) this.lastKnownTruckPos = new Map();
            const recentGateOutMap = new Map();
            recentGateOut.forEach(go => {
                if (go && go.license_plate) {
                    const plateUpper = String(go.license_plate).trim().toUpperCase();
                    const goLaneKey = go.gate_out_lane || 'OUT-01';
                    const goKey = `${plateUpper}|${goLaneKey}|${go.gate_out_time || ''}`;
                    if (isInitial) {
                        // Saat pertama buka halaman, tandai histori lama agar tidak replay
                        this.animatedGateOutKeys.add(goKey);
                    } else if (!this.animatedGateOutKeys.has(goKey)) {
                        recentGateOutMap.set(plateUpper, Object.assign({}, go, { _goKey: goKey }));
                    }
                }
            });

            // Helper universal untuk meluncurkan animasi truk keluar gerbang (kebal selisih jam server & tetap jalan walau masih banyak truk lain di terminal!)
            const spawnIndependentExitTruck = (goObj) => {
                if (!goObj || !this.fleetGroup || !this.createTruckMeshFn) return;
                const goPlate = String(goObj.license_plate || '').trim().toUpperCase();
                if (!goPlate) return;
                if (goObj._goKey) this.animatedGateOutKeys.add(goObj._goKey);
                const exitKey = `EXIT:${goPlate}`;
                if (this.fleetTrucks.has(exitKey)) return;

                let startPos = this.lastKnownTruckPos.get(goPlate) || null;
                const prevOutHint = (startPos && startPos.outLane) ? startPos.outLane : '';
                const existingKey = `T:${goPlate}`;
                const existingEntry = this.fleetTrucks.get(existingKey);
                if (existingEntry) {
                    if (existingEntry.mover) {
                        startPos = { x: existingEntry.mover.x, z: existingEntry.mover.z, heading: existingEntry.mover.heading, outLane: prevOutHint };
                    }
                    if (existingEntry.group && existingEntry.group.parent) existingEntry.group.parent.remove(existingEntry.group);
                    this.fleetTrucks.delete(existingKey);
                }

                // Utamakan lajur fisik tempat truk 3D sedang berdiri mengantre agar melaju LURUS keluar tanpa mundur/pindah lajur zig-zag!
                let exitLane = (startPos && startPos.outLane && startPos.outLane.startsWith('OUT-'))
                    ? startPos.outLane
                    : (goObj.gate_out_lane || activeOutLanes[0] || 'OUT-03');
                if (!startPos) {
                    const holdGn = this.graph.nodes.get(`HOLD_${exitLane}`) || this.graph.nodes.get('GATE_COL_OUT');
                    startPos = holdGn ? { x: holdGn.x, z: holdGn.z, heading: Math.PI / 2 } : { x: 240, z: -115, heading: Math.PI / 2 };
                } else {
                    const startSvg = worldToSvg(startPos.x, startPos.z);
                    if (startSvg.x >= 865 && startSvg.y <= 90) {
                        exitLane = nearestOutLaneByWorldX(startPos.x);
                    }
                }

                const cNo = String(goObj.container_number || '').trim();
                const hasExitBox = Boolean(cNo && cNo !== '-' && cNo !== 'CHASSIS-KOSONG');
                const exitGrp = this.createTruckMeshFn(0x059669);
                const exitWheels = [];
                exitGrp.traverse(ch => {
                    if (ch.isMesh && ch.geometry && ch.geometry.type === 'CylinderGeometry') exitWheels.push(ch);
                });
                let exitBox = null;
                const exitColorMeta = {
                    roleFlow: 'load_out',
                    cargoType: goObj.cargo_type || 'dry',
                    blockKey: 'OUT',
                    meta: goObj
                };
                if (this.createContainerMeshFn && hasExitBox) {
                    const exitCol = this.getFlowColorFn(exitColorMeta.roleFlow, exitColorMeta.cargoType, exitColorMeta.blockKey, exitColorMeta.meta);
                    exitBox = this.createContainerMeshFn(12.0, 2.5, 2.4, exitCol, false, exitColorMeta.cargoType === 'reefer', false);
                    exitBox.position.set(-0.8, 2.55, 0);
                    exitGrp.add(exitBox);
                }
                const startSvgNow = worldToSvg(startPos.x, startPos.z);
                const inOutPlaza = (startSvgNow.x >= 860 && startSvgNow.y <= 95);
                const initExitH = inOutPlaza ? (Math.PI / 2) : (startPos.heading ?? (Math.PI / 2));
                exitGrp.position.set(startPos.x, 0, startPos.z);
                exitGrp.rotation.y = initExitH;
                this.fleetGroup.add(exitGrp);

                // headway: 0 + kurva kontinu tunggal agar truk yang palangnya dibuka melaju MULUS LURUS keluar tanpa stop-and-go atau balik arah!
                const exitMover = new KinematicMover({
                    id: exitKey, kind: 'TRUCK', x: startPos.x, z: startPos.z, heading: initExitH,
                    maxSpeed: 24.0, accel: 12.0, decel: 10.0, wheelRadius: 0.50, filletRadius: 7.0, headway: 0
                });
                const exitEntry = {
                    key: exitKey, plate: goPlate, exiting: true,
                    group: exitGrp, wheels: exitWheels, box: exitBox, _colorSpec: exitColorMeta, mover: exitMover
                };
                this.fleetTrucks.set(exitKey, exitEntry);

                const finishDespawn = () => {
                    if (exitEntry.group && exitEntry.group.parent) exitEntry.group.parent.remove(exitEntry.group);
                    this.fleetTrucks.delete(exitKey);
                    this.seenInsidePlates.delete(goPlate);
                    this.lastKnownTruckPos.delete(goPlate);
                };

                const launchSmoothHighwayCurve = (fromX, fromZ) => {
                    const holdNode = this.graph.nodes.get(`HOLD_${exitLane}`);
                    const scanNode = this.graph.nodes.get(`SCAN_${exitLane}`);
                    const laneX = holdNode ? holdNode.svgX : 960;
                    if (scanNode) this.onPulseRing(scanNode.x, scanNode.z, 0x22c55e);
                    const fSvg = worldToSvg(fromX, fromZ);
                    const rawPts = [new THREE.Vector3(fromX, 0, fromZ)];
                    const pushSvg = (sx, sy) => {
                        const w = svgTo3D(sx, sy);
                        rawPts.push(new THREE.Vector3(w.x, 0, w.z));
                    };
                    if (fSvg.y > -14) pushSvg(laneX, -16);
                    if (fSvg.y > -90) pushSvg(laneX, -94);
                    pushSvg(laneX, -172);
                    pushSvg(Math.max(laneX + 45, 1025), -214);
                    pushSvg(1165, -214);
                    const builtExit = buildFilletCurvePath(rawPts, 7.5);
                    if (!builtExit || builtExit.totalLength < 0.5) {
                        finishDespawn();
                        return;
                    }
                    exitMover.curveData = builtExit;
                    exitMover.traveled = 0;
                    exitMover.targetKey = `EXIT_HWY_${exitLane}`;
                    exitMover.finalHeading = 0;
                    exitMover.onArrive = finishDespawn;
                    exitMover.isMoving = true;
                };

                if (inOutPlaza) {
                    launchSmoothHighwayCurve(startPos.x, startPos.z);
                } else {
                    exitMover.driveAlongSvgPath(this.graph, `HOLD_${exitLane}`, {
                        finalHeading: Math.PI / 2,
                        onArrive: () => launchSmoothHighwayCurve(exitMover.x, exitMover.z)
                    });
                }
            };

            const cfsRampByCtrOrPlate = new Map();
            (physical.cfs_containers || []).forEach((cc, cIdx) => {
                if (!cc || cc.status === 'COMPLETED') return;
                const rNum = Math.max(1, Math.min(5, parseInt(String(cc.ramp_no || '').replace(/\D/g, ''), 10) || (cIdx + 1)));
                const rNode = `CFS_RAMP_D${rNum}`;
                const cnK = String(cc.container_number || '').trim().toUpperCase();
                const plK = String(cc.truck_plate || '').trim().toUpperCase();
                if (cnK && cnK !== '-') cfsRampByCtrOrPlate.set(cnK, rNode);
                if (plK && plK !== '-') cfsRampByCtrOrPlate.set(plK, rNode);
            });
            const resolveCfsRampNode = (trk, fallbackIdx = 0) => {
                const cnK = String(trk?.container_number || '').trim().toUpperCase();
                const plK = String(trk?.license_plate || '').trim().toUpperCase();
                return (cnK && cfsRampByCtrOrPlate.get(cnK))
                    || (plK && cfsRampByCtrOrPlate.get(plK))
                    || `CFS_RAMP_D${(fallbackIdx % 5) + 1}`;
            };

            if (!this.seenInsidePlates) this.seenInsidePlates = new Set();
            const prevSeenInside = new Set(this.seenInsidePlates);
            const activePlatesNow = new Set();
            trucks.forEach(trk => {
                const tp = String(trk?.license_plate || '').trim().toUpperCase();
                if (tp) activePlatesNow.add(tp);
            });
            for (const p of Array.from(this.seenInsidePlates)) {
                if (!activePlatesNow.has(p) && !recentGateOutMap.has(p)) {
                    this.seenInsidePlates.delete(p);
                }
            }
            activePlatesNow.forEach(p => this.seenInsidePlates.add(p));

            let demotedPrimary = null;
            // 1. Primary Hero Truck (sprites.truck) driven seamlessly via Road Graph!
            const primary = trucks[0] || null;
            const truckMover = this.movers.get('truck');
            if (truckMover) {
                const snapOrDriveTruck = (nodeId, finalHeading, laneTag) => {
                    if (isInitial && this.graph.nodes.has(nodeId)) {
                        const gn = this.graph.nodes.get(nodeId);
                        truckMover.setPositionWorld(gn.x, gn.z, finalHeading);
                    } else {
                        this.commandUnitTo('truck', nodeId, { finalHeading, laneTag });
                    }
                };

                if (primary) {
                    this.exitingPrimaryActive = false;
                    this.hasTruckSeenInside = true;
                    if (twin3DUnits.truck && twin3DUnits.truck.group) twin3DUnits.truck.group.visible = true;
                    const laneCode = primary.gate_lane || 'IN-01';
                    const plate = String(primary.license_plate || '').trim().toUpperCase();
                    if (!isInitial && plate && this.lastPrimaryPlate && plate !== this.lastPrimaryPlate) {
                        // Reset flag CFS dari truk primary sebelumnya agar truk CFS berikutnya tetap melaju dari gerbang!
                        truckMover.cfsDocked = false;
                        // Simpan posisi live primary lama agar jika tergeser ke fleetTrucks (trucks[1..]) tidak teleport balik ke gerbang!
                        demotedPrimary = {
                            plate: this.lastPrimaryPlate,
                            x: truckMover.x,
                            z: truckMover.z,
                            heading: truckMover.heading
                        };
                        this.lastKnownTruckPos.set(this.lastPrimaryPlate, {
                            x: truckMover.x,
                            z: truckMover.z,
                            heading: truckMover.heading
                        });
                        // Jika truk primary sebelumnya baru Gate-Out, luncurkan animasi exit mandiri dari posisi terakhirnya
                        const prevExitGo = recentGateOutMap.get(this.lastPrimaryPlate);
                        if (prevExitGo) {
                            spawnIndependentExitTruck(prevExitGo);
                        }

                        // Jika primary baru sudah ada di fleetTrucks, teruskan posisinya tanpa teleport!
                        const promotedKey = `T:${primary.license_plate || primary.id || ''}`;
                        const promotedEntry = this.fleetTrucks.get(promotedKey);
                        if (promotedEntry && promotedEntry.mover) {
                            truckMover.setPositionWorld(promotedEntry.mover.x, promotedEntry.mover.z, promotedEntry.mover.heading);
                            if (promotedEntry.group && promotedEntry.group.parent) promotedEntry.group.parent.remove(promotedEntry.group);
                            this.fleetTrucks.delete(promotedKey);
                        } else if (!isWaitGateOutTruck(primary) && !prevSeenInside.has(plate)) {
                            // Truk baru hasil Scan Gate-In (termasuk status in_yard/loading/at_gate) WAJIB mulai dari luar palang PRE_IN agar melaju melewati gerbang -> jalan -> blok!
                            const preNode = this.graph.nodes.get(`PRE_${laneCode}`) || this.graph.nodes.get('HWY_IN');
                            if (preNode) truckMover.setPositionWorld(preNode.x, preNode.z, -Math.PI / 2);
                        }
                    } else if (!isInitial && plate && !this.lastPrimaryPlate && !isWaitGateOutTruck(primary) && !prevSeenInside.has(plate)) {
                        truckMover.cfsDocked = false;
                        const preNode = this.graph.nodes.get(`PRE_${laneCode}`) || this.graph.nodes.get('HWY_IN');
                        if (preNode) truckMover.setPositionWorld(preNode.x, preNode.z, -Math.PI / 2);
                    }
                    this.lastPrimaryPlate = plate;
                    const primaryBlk = String(primary.target_block || 'B').toUpperCase();
                    const primaryCtype = primaryBlk === 'REEFER' ? 'reefer' : (primaryBlk === 'CFS' ? 'lcl' : 'dry');
                    const primaryRole = isWaitGateOutTruck(primary) ? 'load_out' : 'unload_in';
                    twin3DUnits.truck._colorSpec = { roleFlow: primaryRole, cargoType: primaryCtype, blockKey: primaryBlk, meta: primary };
                    if (twin3DUnits.truck.cargoContainer && this.setContainerColorFn) {
                        this.setContainerColorFn(
                            twin3DUnits.truck.cargoContainer,
                            this.getFlowColorFn(primaryRole, primaryCtype, primaryBlk, primary)
                        );
                    }
                    const laneLive = lanesMap[laneCode] || {};
                    const barrierOpen = (laneLive.barrier === 'OPEN');

                    if (primary.status === 'at_gate') {
                        if (isWaitGateOutTruck(primary)) {
                            const { outCode, targetNode, outOpen } = allocateWaitOutSlot(primary, 0);
                            snapOrDriveTruck(targetNode, Math.PI / 2, outCode);
                            if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer) {
                                twin3DUnits.truck.cargoContainer.visible = truckCarriesContainerNow(primary);
                            }
                            const waitClrLbl = primary.gate_out_ready
                                ? `${outCode} • SIAP OUT ✓`
                                : (primary.billing_paid === false
                                    ? `${outCode} • BELUM BAYAR`
                                    : `${outCode} • BELUM SETUJU`);
                            this.onUpdateLabel('truck', primary.license_plate, outOpen ? `${outCode} GATE-OUT` : waitClrLbl);
                        } else {
                            inLaneQueueCounts[laneCode] = (inLaneQueueCounts[laneCode] || 0) + 1;
                            const targetNode = barrierOpen ? `EXIT_${laneCode}` : `SCAN_${laneCode}`;
                            snapOrDriveTruck(targetNode, -Math.PI / 2, laneCode);
                            if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer) {
                                twin3DUnits.truck.cargoContainer.visible = truckCarriesContainerNow(primary);
                            }
                            this.onUpdateLabel('truck', primary.license_plate, `${laneCode} (OCR/VGM)`);
                        }
                    } else if (primary.status === 'in_yard') {
                        const blk = String(primary.target_block || 'B').toUpperCase();
                        const isCfsPrim = (blk === 'CFS');
                        const ap = isCfsPrim
                            ? { nodeId: resolveCfsRampNode(primary, 0), heading: Math.PI / 2 }
                            : resolveApronTargetForBlock(blk, primary.target_bay || 2);
                        truckMover.cfsPlate = isCfsPrim ? plate : '';
                        truckMover.cfsCtr = isCfsPrim ? String(primary.container_number || '').trim().toUpperCase() : '';
                        truckMover.isCfsTarget = isCfsPrim;
                        if (isInitial && isCfsPrim) {
                            truckMover.cfsDocked = true;
                            if (twin3DUnits.truck && twin3DUnits.truck.group) twin3DUnits.truck.group.visible = false;
                        } else if (isCfsPrim && !truckMover.cfsDocked) {
                            this.commandUnitTo('truck', ap.nodeId, {
                                finalHeading: ap.heading,
                                laneTag: laneCode,
                                onArrive: () => {
                                    truckMover.cfsDocked = true;
                                    if (twin3DUnits.truck && twin3DUnits.truck.group) twin3DUnits.truck.group.visible = false;
                                    if (typeof window !== 'undefined' && typeof window.onTwinCfsTruckArrived === 'function') {
                                        window.onTwinCfsTruckArrived();
                                    }
                                }
                            });
                            if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer) {
                                twin3DUnits.truck.cargoContainer.visible = Boolean(primary.container_number);
                            }
                            this.onUpdateLabel('truck', primary.license_plate, `MENUJU RAMPA CFS`);
                        } else if (!isCfsPrim) {
                            truckMover.cfsDocked = false;
                            snapOrDriveTruck(ap.nodeId, ap.heading, laneCode);
                            if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer) {
                                twin3DUnits.truck.cargoContainer.visible = truckCarriesContainerNow(primary);
                            }
                            this.onUpdateLabel('truck', primary.license_plate, isPickupMissionTruck(primary) ? `JEMPUT KE BLOK ${blk}` : `MENUJU BLOK ${blk}`);
                        }
                    } else if (primary.status === 'loading') {
                        const blk = primary.target_block || 'B';
                        const ap = resolveApronTargetForBlock(blk, primary.target_bay || 2);
                        snapOrDriveTruck(ap.nodeId, ap.heading, laneCode);
                        const arrivedAtApron = !truckMover.isMoving && Math.hypot(
                            svgTo3D(ap.slotX, ap.slotY).x - truckMover.x,
                            svgTo3D(ap.slotX, ap.slotY).z - truckMover.z
                        ) < 28;
                        if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer && arrivedAtApron) {
                            twin3DUnits.truck.cargoContainer.visible = false;
                        }
                        this.onUpdateLabel('truck', primary.license_plate, arrivedAtApron ? 'LIFT-OFF APRON' : `KE APRON BLOK ${blk}`);
                    } else {
                        snapOrDriveTruck(`WAIT_${laneCode}`, -Math.PI / 2, laneCode);
                        if (twin3DUnits.truck && twin3DUnits.truck.cargoContainer) {
                            twin3DUnits.truck.cargoContainer.visible = truckCarriesContainerNow(primary);
                        }
                        this.onUpdateLabel('truck', primary.license_plate, `ANTRE ${laneCode}`);
                    }
                    if (plate) {
                        const curWaitOut = (primary.status === 'at_gate' && isWaitGateOutTruck(primary))
                            ? (allocateWaitOutSlot(primary).outCode || '')
                            : '';
                        this.lastKnownTruckPos.set(plate, {
                            x: truckMover.x,
                            z: truckMover.z,
                            heading: truckMover.heading,
                            outLane: curWaitOut || primary.assigned_out_lane || primary.gate_out_lane || ''
                        });
                    }
                } else {
                    if (this.lastPrimaryPlate && recentGateOutMap.has(this.lastPrimaryPlate)) {
                        this.lastKnownTruckPos.set(this.lastPrimaryPlate, {
                            x: truckMover.x,
                            z: truckMover.z,
                            heading: truckMover.heading
                        });
                    }
                    if (twin3DUnits.truck && twin3DUnits.truck.group) twin3DUnits.truck.group.visible = false;
                    truckMover.curveData = null;
                    truckMover.isMoving = false;
                    truckMover.speed = 0;
                    truckMover.cfsDocked = false;
                    this.hasTruckSeenInside = false;
                    this.lastPrimaryPlate = '';
                    this.onUpdateLabel('truck', 'TRUK', 'STANDBY');
                }
            }

            // Luncurkan animasi Gate-Out untuk SELURUH truk yang baru saja keluar (baik dari primary, fleet, maupun antrean belakang!)
            if (!isInitial && recentGateOutMap.size > 0) {
                recentGateOutMap.forEach((goItem) => {
                    spawnIndependentExitTruck(goItem);
                });
            }

            // 2. Persistent Secondary Gate & Transit Fleet (replaces destructive remove/add teleports!)
            if (!this.fleetGroup || !this.createTruckMeshFn) return;

            const desired = new Map();
            const cabPalette = [0x0284c7, 0x0f766e, 0xd97706, 0x4f46e5, 0xe11d48];

            trucks.slice(1, 16).forEach((t, idx) => {
                const isCfsTruck = (t.status === 'in_yard' && String(t.target_block || '').toUpperCase() === 'CFS');
                const key = `T:${t.license_plate || t.id || idx}`;
                const laneCode = (gateLaneMap && gateLaneMap[t.gate_lane])
                    ? t.gate_lane
                    : `IN-0${(idx % 5) + 2}`;
                const laneLive = lanesMap[laneCode] || {};
                const barrierOpen = (laneLive.barrier === 'OPEN');

                let nodeId = `WAIT_${laneCode}`;
                let finalH = -Math.PI / 2;
                let hasBox = truckCarriesContainerNow(t);
                let assignedWaitOutCode = '';
                if (t.status === 'at_gate') {
                    if (isWaitGateOutTruck(t)) {
                        const outAlloc = allocateWaitOutSlot(t, idx + 1);
                        nodeId = outAlloc.targetNode;
                        assignedWaitOutCode = outAlloc.outCode || '';
                        finalH = Math.PI / 2;
                    } else {
                        const inPos = (inLaneQueueCounts[laneCode] || 0);
                        inLaneQueueCounts[laneCode] = inPos + 1;
                        nodeId = inPos === 0
                            ? (barrierOpen ? `EXIT_${laneCode}` : `SCAN_${laneCode}`)
                            : (inPos === 1 ? `WAIT_${laneCode}` : `PRE_${laneCode}`);
                    }
                } else if (t.status === 'in_yard' || t.status === 'loading') {
                    if (isCfsTruck) {
                        nodeId = resolveCfsRampNode(t, idx + 1);
                        finalH = Math.PI / 2;
                    } else {
                        const ap = resolveApronTargetForBlock(t.target_block || 'B', t.target_bay || ((idx % 3) + 1));
                        nodeId = ap.nodeId;
                        finalH = ap.heading;
                    }
                    if (t.status === 'loading') hasBox = false;
                } else if (idx >= 5) {
                    nodeId = `PRE_${laneCode}`;
                }

                const tPlate = String(t.license_plate || '').toUpperCase();
                const tCtr = String(t.container_number || '').trim().toUpperCase();
                const isDemoted = Boolean(demotedPrimary && tPlate && demotedPrimary.plate === tPlate);
                const preInNode = this.graph.nodes.get(`PRE_${laneCode}`) || this.graph.nodes.get('HWY_IN');
                const spawnAtGateIn = (!isInitial && !isDemoted && !isWaitGateOutTruck(t) && !prevSeenInside.has(tPlate));
                const initSvgPt = spawnAtGateIn
                    ? (preInNode ? { x: preInNode.svgX, y: preInNode.svgY } : { x: 735, y: -158 })
                    : (this.graph.nodes.has(nodeId)
                        ? { x: this.graph.nodes.get(nodeId).svgX, y: this.graph.nodes.get(nodeId).svgY }
                        : { x: 735, y: -158 });

                const fBlk = String(t.target_block || 'B').toUpperCase();
                const fCtype = fBlk === 'REEFER' ? 'reefer' : (isCfsTruck ? 'lcl' : 'dry');
                const fRole = isWaitGateOutTruck(t) ? 'load_out' : 'unload_in';
                const fColorSpec = { roleFlow: fRole, cargoType: fCtype, blockKey: fBlk, meta: t };

                desired.set(key, {
                    key,
                    plate: tPlate,
                    containerNumber: tCtr,
                    isCfsTruck,
                    cabColor: isCfsTruck ? 0xd97706 : cabPalette[idx % cabPalette.length],
                    boxColor: this.getFlowColorFn(fRole, fCtype, fBlk, t),
                    colorSpec: fColorSpec,
                    isReefer: fBlk === 'REEFER',
                    hasBox,
                    nodeId,
                    finalH,
                    initH: spawnAtGateIn ? -Math.PI / 2 : finalH,
                    initWorld: isDemoted ? { x: demotedPrimary.x, z: demotedPrimary.z, heading: demotedPrimary.heading } : null,
                    laneCode,
                    waitOutLane: assignedWaitOutCode,
                    initSvg: initSvgPt
                });
            });

            // Also persist in_transit_containers without duplicating plates already shown
            (physical.in_transit_containers || []).slice(0, 3).forEach((tr, idx) => {
                const cn = String(tr.container_number || '').trim().toUpperCase();
                if (cn && activeContainersOnTrucks.has(cn)) return;
                const key = `TR:${cn || idx}`;
                if (desired.has(key)) return;
                const ap = resolveApronTargetForBlock(tr.block || 'B', tr.bay || (idx + 1));
                const trInLane = `IN-0${(idx % 6) + 1}`;
                const preTrNode = this.graph.nodes.get(`PRE_${trInLane}`) || this.graph.nodes.get('HWY_IN');
                desired.set(key, {
                    key,
                    cabColor: 0xea580c,
                    boxColor: this.getFlowColorFn('unload_in', tr.type, tr.block, tr),
                    colorSpec: { roleFlow: 'unload_in', cargoType: tr.type, blockKey: tr.block, meta: tr },
                    isReefer: tr.type === 'reefer',
                    hasBox: true,
                    nodeId: ap.nodeId,
                    finalH: ap.heading,
                    initH: isInitial ? ap.heading : -Math.PI / 2,
                    initWorld: null,
                    laneCode: trInLane,
                    initSvg: isInitial && this.graph.nodes.has(ap.nodeId)
                        ? { x: this.graph.nodes.get(ap.nodeId).svgX, y: this.graph.nodes.get(ap.nodeId).svgY }
                        : (preTrNode ? { x: preTrNode.svgX, y: preTrNode.svgY } : { x: 735, y: -158 })
                });
            });

            // Drive recently gated-out trucks cleanly out through OUT-01..04 -> HWY_E before despawn
            Array.from(this.fleetTrucks.keys()).forEach(k => {
                if (!desired.has(k)) {
                    const entry = this.fleetTrucks.get(k);
                    if (entry && !entry.exiting && !isInitial && entry.plate && recentGateOutMap.has(entry.plate)) {
                        entry.exiting = true;
                        const goInfo = recentGateOutMap.get(entry.plate);
                        const outLane = (goInfo && goInfo.gate_out_lane) || 'OUT-01';
                        const steps = resolveOutExitSteps(outLane, entry.mover);
                        const runFleetExit = (idx) => {
                            if (idx >= steps.length) {
                                if (entry.group && entry.group.parent) entry.group.parent.remove(entry.group);
                                if (entry.plate) this.seenInsidePlates.delete(entry.plate);
                                this.fleetTrucks.delete(k);
                                return;
                            }
                            const nid = steps[idx];
                            const isLast = (idx === steps.length - 1);
                            entry.mover.driveAlongSvgPath(this.graph, nid, {
                                finalHeading: isLast ? 0 : Math.PI / 2,
                                maxSpeedMps: nid.startsWith('SCAN_') ? 8.5 : 15.0,
                                onArrive: () => {
                                    if (nid.startsWith('SCAN_')) {
                                        const sn = this.graph.nodes.get(nid);
                                        if (sn) this.onPulseRing(sn.x, sn.z, 0x22c55e);
                                    }
                                    runFleetExit(idx + 1);
                                }
                            });
                        };
                        runFleetExit(0);
                        return;
                    }
                    if (entry && entry.exiting) return;
                    if (entry && entry.group && entry.group.parent) {
                        entry.group.parent.remove(entry.group);
                    }
                    this.fleetTrucks.delete(k);
                }
            });

            // Spawn or redirect persistent fleet entities smoothly
            desired.forEach((spec, key) => {
                let entry = this.fleetTrucks.get(key);
                if (!entry) {
                    const grp = this.createTruckMeshFn(spec.cabColor);
                    const wheels = [];
                    grp.traverse(ch => {
                        if (ch.isMesh && ch.geometry && ch.geometry.type === 'CylinderGeometry') {
                            wheels.push(ch);
                        }
                    });
                    let box = null;
                    if (this.createContainerMeshFn) {
                        box = this.createContainerMeshFn(12.0, 2.5, 2.4, spec.boxColor, false, spec.isReefer, false);
                        box.position.set(-0.8, 2.55, 0);
                        box.visible = spec.hasBox;
                        grp.add(box);
                    }

                    const sp3d = spec.initWorld
                        ? { x: spec.initWorld.x, z: spec.initWorld.z }
                        : svgTo3D(spec.initSvg.x, spec.initSvg.y);
                    const startH = spec.initWorld
                        ? spec.initWorld.heading
                        : (typeof spec.initH === 'number' ? spec.initH : spec.finalH);
                    grp.position.set(sp3d.x, 0, sp3d.z);
                    grp.rotation.y = startH;
                    this.fleetGroup.add(grp);

                    const mover = new KinematicMover({
                        id: key,
                        kind: 'TRUCK',
                        x: sp3d.x,
                        z: sp3d.z,
                        heading: startH,
                        maxSpeed: 21.0,
                        accel: 9.0,
                        decel: 12.0,
                        wheelRadius: 0.50,
                        filletRadius: 6.2,
                        headway: 18.0
                    });
                    entry = {
                        key, plate: spec.plate || '', containerNumber: spec.containerNumber || '',
                        isCfsTruck: Boolean(spec.isCfsTruck), cfsDocked: Boolean(isInitial && spec.isCfsTruck),
                        group: grp, wheels, box, _colorSpec: spec.colorSpec || null, mover, exiting: false
                    };
                    this.fleetTrucks.set(key, entry);
                }

                entry.exiting = false;
                entry.isCfsTruck = Boolean(spec.isCfsTruck);
                entry.containerNumber = spec.containerNumber || entry.containerNumber || '';
                entry._colorSpec = spec.colorSpec || entry._colorSpec || null;
                if (entry.box) {
                    entry.box.visible = spec.hasBox;
                    if (this.setContainerColorFn && typeof spec.boxColor === 'number') {
                        this.setContainerColorFn(entry.box, spec.boxColor);
                    }
                }
                if (entry.isCfsTruck && entry.cfsDocked) {
                    if (entry.group) entry.group.visible = false;
                } else {
                    if (entry.group) entry.group.visible = true;
                    if (isInitial && this.graph.nodes.has(spec.nodeId)) {
                        const gn = this.graph.nodes.get(spec.nodeId);
                        entry.mover.setPositionWorld(gn.x, gn.z, spec.finalH);
                    } else {
                        entry.mover.driveAlongSvgPath(this.graph, spec.nodeId, {
                            finalHeading: spec.finalH,
                            laneTag: spec.laneCode,
                            onArrive: entry.isCfsTruck ? () => {
                                entry.cfsDocked = true;
                                if (entry.group) entry.group.visible = false;
                                if (typeof window !== 'undefined' && typeof window.onTwinCfsTruckArrived === 'function') {
                                    window.onTwinCfsTruckArrived();
                                }
                            } : null
                        });
                    }
                }
                if (entry.plate && entry.mover) {
                    this.lastKnownTruckPos.set(entry.plate, {
                        x: entry.mover.x,
                        z: entry.mover.z,
                        heading: entry.mover.heading,
                        outLane: spec.waitOutLane || ''
                    });
                }
            });
        }

        // Cek apakah truk CFS sedang dalam perjalanan dari palang Gate-In menuju Rampa D1-D5 (belum boleh pop statis di rampa)
        isCfsTruckEnRoute(plateRaw, ctrRaw) {
            const p = String(plateRaw || '').trim().toUpperCase();
            const c = String(ctrRaw || '').trim().toUpperCase();
            const tm = this.movers.get('truck');
            if (tm && tm.isCfsTarget && !tm.cfsDocked) {
                if ((p && tm.cfsPlate === p) || (c && tm.cfsCtr === c)) return true;
            }
            for (const entry of this.fleetTrucks.values()) {
                if (!entry || !entry.isCfsTruck || entry.cfsDocked) continue;
                if ((p && entry.plate === p) || (c && entry.containerNumber === c)) return true;
            }
            return false;
        }

        // Check if a vehicle unit is physically stopped at its apron destination (used by RTG handshake)
        isUnitReadyAtApron(key, svgX, svgY, toleranceM = 8.0) {
            const mover = this.movers.get(key);
            if (!mover) return true;
            const target3D = svgTo3D(svgX, svgY);
            const dist = Math.hypot(target3D.x - mover.x, target3D.z - mover.z);
            return !mover.isMoving && dist <= toleranceM;
        }

        // Update all road movers, persistent fleet, MHE hydraulic joints, and trains each frame
        tick(timeMs, ctx = {}) {
            const nowMs = timeMs || performance.now();
            const dt = this.lastFrameMs > 0
                ? Math.min(DEFAULT_MAX_DT, Math.max(0.001, (nowMs - this.lastFrameMs) / 1000))
                : 0.016;
            this.lastFrameMs = nowMs;

            const sprites = ctx.sprites || {};
            const twin3DUnits = ctx.twin3DUnits || {};
            const spriteDomMap = ctx.spriteDomMap || {};
            const railChoreoActive = Boolean(ctx.railChoreoActive);
            const yardRtgMeta = ctx.yardRtgMeta || {};

            // Collect ONLY visible, non-exiting road/truck movers for headway awareness (invisible/exiting trucks must never block others!)
            const roadPool = [];
            this.movers.forEach((m, key) => {
                if (key === 'truck' || key.startsWith('tt') || key.startsWith('railQueue')) {
                    const u3 = twin3DUnits[key];
                    if (u3 && u3.group && u3.group.visible === false) return;
                    roadPool.push(m);
                }
            });
            this.fleetTrucks.forEach(entry => {
                if (entry && entry.mover && !entry.exiting && (!entry.group || entry.group.visible !== false)) {
                    roadPool.push(entry.mover);
                }
            });

            let activeUnitCount = 0;

            // 1. Update sprite movers (`truck`, `RS-01..04`, `FL-01..04`, `TT-01..02`)
            this.movers.forEach((mover, key) => {
                if (yardRtgMeta[key]) return;
                if (railChoreoActive && (key === 'rtg01' || key === 'tt01' || key === 'tt02' || key.startsWith('railQueue'))) return;

                const sp = sprites[key];
                const u3d = twin3DUnits[key];
                if (!sp) return;

                // Sync sp.targetX/Y only for legacy external overrides (skip while active equipJob or already synced)
                const spKey = `${Math.round(sp.targetX)}_${Math.round(sp.targetY)}`;
                const tPos3 = svgTo3D(sp.targetX, sp.targetY);
                const endDist = mover.curveData
                    ? Math.hypot(mover.curveData.endPoint.x - tPos3.x, mover.curveData.endPoint.z - tPos3.z)
                    : Math.hypot(mover.x - tPos3.x, mover.z - tPos3.z);

                if (key !== 'truck' && !this.equipJobs.has(key) && endDist > 2.0 && mover._lastAutoSpKey !== spKey) {
                    mover._lastAutoSpKey = spKey;
                    mover.driveAlongSvgPath(this.graph, { x: sp.targetX, y: sp.targetY });
                }

                const peers = (key === 'truck' || key.startsWith('tt')) ? roadPool : [];
                const res = mover.step(dt, peers);
                if (mover.isMoving) activeUnitCount++;

                const curSvg = worldToSvg(mover.x, mover.z);
                sp.currentX = curSvg.x;
                sp.currentY = curSvg.y;
                sp.heading = mover.heading;
                sp.isMoving = mover.isMoving;

                if (u3d && u3d.group) {
                    u3d.group.position.set(mover.x, 0, mover.z);
                    u3d.group.rotation.y = mover.heading;
                    if (res.movedDist > 0.001 && u3d.wheels) {
                        const dSpin = res.movedDist / Math.max(0.25, mover.wheelRadius);
                        for (let wi = 0; wi < u3d.wheels.length; wi++) {
                            u3d.wheels[wi].rotation.z -= dSpin;
                        }
                    }

                    this._stepEquipmentActuators(key, u3d, sp, mover, dt, nowMs, () => { activeUnitCount++; });
                }

                const domId = spriteDomMap[key];
                if (domId) {
                    const svgEl = document.getElementById(domId);
                    if (svgEl) svgEl.setAttribute('transform', `translate(${sp.currentX.toFixed(1)}, ${sp.currentY.toFixed(1)})`);
                }
            });

            // 2. Update persistent gate/transit fleet trucks
            this.fleetTrucks.forEach(entry => {
                if (!entry || !entry.group || !entry.mover) return;
                const res = entry.mover.step(dt, entry.exiting ? [] : roadPool);
                if (entry.mover.isMoving) activeUnitCount++;
                entry.group.position.set(entry.mover.x, 0, entry.mover.z);
                entry.group.rotation.y = entry.mover.heading;
                if (res.movedDist > 0.001 && entry.wheels) {
                    const dSpin = res.movedDist / 0.50;
                    for (let wi = 0; wi < entry.wheels.length; wi++) {
                        entry.wheels[wi].rotation.z -= dSpin;
                    }
                }
            });

            // 3. Smooth heavy freight train accel / brake kinematics + per-car portal tunnel clipping
            if (Array.isArray(ctx.trainPairs)) {
                const railOriginX = ctx.railOriginX || 0;
                ctx.trainPairs.forEach((pair, idx) => {
                    if (!pair || !pair.grp || !pair.st) return;
                    const slotKey = idx === 0 ? 't1' : 't2';
                    const entryX = (typeof pair.st.entryX === 'number') ? pair.st.entryX : -324;
                    const exitX  = (typeof pair.st.exitX === 'number') ? pair.st.exitX : 182;
                    const diff   = pair.st.targetX - pair.st.x;
                    if (Math.abs(diff) > 0.15) {
                        activeUnitCount++;
                        pair.grp.visible = true;
                        const dir = diff > 0 ? 1 : -1;
                        const dist = Math.abs(diff);
                        const vBrake = Math.sqrt(2 * 3.8 * dist);
                        const vDes = Math.min(28.0, vBrake);
                        let v = this.trainVelocity[slotKey] || 0;
                        v = v < vDes ? Math.min(vDes, v + 10.5 * dt) : Math.max(vDes, v - 5.2 * dt);
                        this.trainVelocity[slotKey] = v;
                        const stepD = Math.min(dist, v * dt);
                        pair.st.x += dir * stepD;
                        if (pair.st.wheels && pair.st.wheels.length) {
                            const spin = (dir * stepD) / 0.32;
                            pair.st.wheels.forEach(w => { w.rotation.z -= spin; });
                        }
                    } else {
                        pair.st.x = pair.st.targetX;
                        this.trainVelocity[slotKey] = 0;
                        const stL = String(pair.st.lastStatus || 'scheduled').toLowerCase();
                        if ((stL === 'departed' && pair.st.x >= exitX - 2.0) || (stL === 'scheduled' && pair.st.x <= entryX + 2.0)) {
                            pair.st.departedSettled = true;
                            pair.grp.visible = false;
                        } else if (stL === 'loading' || stL === 'arrived' || stL === 'unloading') {
                            pair.grp.visible = true;
                        }
                    }
                    pair.grp.position.x = railOriginX + pair.st.x;
                    if (Array.isArray(pair.st.carSegments)) {
                        for (let ci = 0; ci < pair.st.carSegments.length; ci++) {
                            const seg = pair.st.carSegments[ci];
                            if (seg && seg.obj) {
                                const relX = pair.st.x + seg.localX;
                                seg.obj.visible = (relX >= -168.5 && relX <= 168.5);
                            }
                        }
                    }
                });
            }

            // Count active RTG/Rail choreography in active badge count
            if (ctx.railActiveCount) activeUnitCount += ctx.railActiveCount;
            if (ctx.yardRtgActiveCount) activeUnitCount += ctx.yardRtgActiveCount;

            this.badgeUpdateAccum += dt;
            if (this.badgeUpdateAccum >= 0.25) {
                this.badgeUpdateAccum = 0;
                if (activeUnitCount !== this.badgeBusyCache) {
                    this.badgeBusyCache = activeUnitCount;
                    const badge = document.getElementById('twinMotionStateBadge');
                    const txt = document.getElementById('twinMotionStateText');
                    if (badge && txt) {
                        if (activeUnitCount > 0) {
                            badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-amber-100 text-amber-800 border border-amber-300 transition-colors';
                            txt.textContent = `Operasional Aktif (${activeUnitCount} Unit)`;
                        } else {
                            badge.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider bg-slate-100 text-slate-600 border border-slate-200 transition-colors';
                            txt.textContent = 'Standby';
                        }
                    }
                }
            }

            return dt;
        }

        // Realistic actuator state-machine for Reach Stackers (boomPivot) & Forklifts (forkCarriage)
        _stepEquipmentActuators(key, u3d, sp, mover, dt, nowMs, onMarkActive) {
            const job = this.equipJobs.get(key);
            const lerpRate = 1 - Math.exp(-6.5 * dt);

            if (job) {
                if (!mover.isMoving) onMarkActive();
                if (job.phase === 'TRAVEL') {
                    // Travel posture: boom low-safe angle, fork slightly raised above floor
                    if (u3d.boomPivot && u3d.spreaderPivot) {
                        u3d.boomPivot.rotation.z += (0.28 - u3d.boomPivot.rotation.z) * lerpRate;
                        u3d.spreaderPivot.rotation.z = -u3d.boomPivot.rotation.z;
                    }
                    if (u3d.forkCarriage) {
                        u3d.forkCarriage.position.y += (0.65 - u3d.forkCarriage.position.y) * lerpRate;
                    }
                    if (u3d.beacon && u3d.beacon.material) {
                        const flash = Math.sin(nowMs * 0.012) > 0;
                        u3d.beacon.material.color.setHex(flash ? 0xf97316 : 0xfacc15);
                    }
                    return;
                }

                job.timer += dt;
                if (job.phase === 'ALIGN') {
                    if (job.timer >= 0.45) {
                        job.phase = 'ACTUATE';
                        job.timer = 0;
                    }
                } else if (job.phase === 'ACTUATE') {
                    const dur = 1.65;
                    const p = Math.min(1, job.timer / dur);

                    if (u3d.boomPivot && u3d.spreaderPivot) {
                        // Reach Stacker lifts/extends boom based on target tier (T1 low -> T4 high)
                        const tierAngle = 0.14 + (job.tier - 1) * 0.14;
                        const curve = Math.sin(p * Math.PI);
                        const targetAngle = 0.28 + (tierAngle - 0.28) * curve + (job.hasBox ? 0.08 : -0.10) * curve;
                        u3d.boomPivot.rotation.z += (targetAngle - u3d.boomPivot.rotation.z) * (1 - Math.exp(-9 * dt));
                        u3d.spreaderPivot.rotation.z = -u3d.boomPivot.rotation.z;
                    }
                    if (u3d.forkCarriage) {
                        // Forklift lifts pallet cleanly, then places it down
                        const targetFork = job.mode === 'CFS_PICK'
                            ? (p < 0.5 ? 0.35 : 1.55 * ((p - 0.5) * 2))
                            : (1.45 * (1 - p) + 0.35 * p);
                        u3d.forkCarriage.position.y += (Math.max(0.35, targetFork) - u3d.forkCarriage.position.y) * (1 - Math.exp(-9 * dt));
                    }

                    if (p >= 0.55 && !job.actuatedDone) {
                        job.actuatedDone = true;
                        if (job.pulseWorld) {
                            this.onPulseRing(job.pulseWorld.x, job.pulseWorld.z, job.pulseColor);
                        }
                        if (typeof job.onActuated === 'function') job.onActuated(job, u3d);
                    }

                    if (p >= 1) {
                        job.phase = 'RETRACT';
                        job.timer = 0;
                    }
                } else if (job.phase === 'RETRACT') {
                    if (u3d.boomPivot && u3d.spreaderPivot) {
                        u3d.boomPivot.rotation.z += (0.32 - u3d.boomPivot.rotation.z) * lerpRate;
                        u3d.spreaderPivot.rotation.z = -u3d.boomPivot.rotation.z;
                    }
                    if (u3d.forkCarriage) {
                        u3d.forkCarriage.position.y += (0.55 - u3d.forkCarriage.position.y) * lerpRate;
                    }
                    if (job.timer >= 0.55) {
                        this.equipJobs.delete(key);
                        sp.isActiveJob = false;
                        const settledSvg = worldToSvg(mover.x, mover.z);
                        sp.targetX = settledSvg.x;
                        sp.targetY = settledSvg.y;
                        mover._lastAutoSpKey = `${Math.round(sp.targetX)}_${Math.round(sp.targetY)}`;
                        if (job.doneLabel) this.onUpdateLabel(key, job.labelId, job.doneLabel);
                    }
                }

                if (u3d.beacon && u3d.beacon.material) {
                    const flash = Math.sin(nowMs * 0.015) > 0;
                    u3d.beacon.material.color.setHex(flash ? 0xf97316 : 0xfacc15);
                }
                return;
            }

            // Standby posture (stationary, smooth settle — zero fake oscillatory bobbing!)
            if (u3d.boomPivot && u3d.spreaderPivot) {
                const restBoom = sp.carried ? 0.38 : 0.32;
                u3d.boomPivot.rotation.z += (restBoom - u3d.boomPivot.rotation.z) * lerpRate;
                u3d.spreaderPivot.rotation.z = -u3d.boomPivot.rotation.z;
                if (u3d.beacon && u3d.beacon.material) {
                    const colorHex = mover.isMoving
                        ? (Math.sin(nowMs * 0.012) > 0 ? 0xf97316 : 0xfacc15)
                        : 0xfbbf24;
                    u3d.beacon.material.color.setHex(colorHex);
                }
            }
            if (u3d.forkCarriage) {
                const restFork = sp.carried ? 0.95 : 0.45;
                u3d.forkCarriage.position.y += (restFork - u3d.forkCarriage.position.y) * lerpRate;
            }
        }
    }

    const polylineCache = new Map();
    function sampleSmoothPolyline(ptsSvg, progress, filletRadiusM = 5.5) {
        if (!Array.isArray(ptsSvg) || ptsSvg.length === 0) return { x: 0, y: 0, heading: 0 };
        if (ptsSvg.length === 1) return { x: ptsSvg[0].x, y: ptsSvg[0].y, heading: 0 };

        const sig = `${filletRadiusM.toFixed(1)}|${ptsSvg.map(p => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(';')}`;
        let built = polylineCache.get(sig);
        if (!built) {
            const vecs = ptsSvg.map(p => {
                const w = svgTo3D(p.x, p.y);
                return new THREE.Vector3(w.x, 0, w.z);
            });
            built = buildFilletCurvePath(vecs, filletRadiusM);
            if (polylineCache.size > 48) {
                const firstKey = polylineCache.keys().next().value;
                polylineCache.delete(firstKey);
            }
            polylineCache.set(sig, built);
        }

        const p = Math.max(0, Math.min(1, progress));
        // Smooth ease-in-out speed profile along shuttle route so shuttles accelerate & brake softly
        const easedP = p < 0.5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2;
        const s = sampleBuiltCurve(built, easedP);
        const svgPt = worldToSvg(s.x, s.z);
        return { x: svgPt.x, y: svgPt.y, heading: s.heading };
    }

    global.TwinMotionEngine = {
        TerminalRoadGraph,
        KinematicMover,
        TwinMotionController,
        buildFilletCurvePath,
        sampleBuiltCurve,
        sampleSmoothPolyline,
        dampAngle,
        resolveApronTargetForBlock,
        svgTo3D,
        worldToSvg,
        headingFromVector,
        BLOCK_CENTERS_SVG
    };
})(window);
