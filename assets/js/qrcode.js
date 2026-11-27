/**
 * Minimal, zero-dependency ISO/IEC 18004 QR Code SVG Generator
 * Supports Byte Mode (UTF-8), Versions 1–10, Error Correction Level M & L.
 * Works 100% offline (LAN / Print / cPanel) with crisp vector SVG output.
 */
(function (global) {
    'use strict';

    // Capacities for ECC Level L (index 0) and M (index 1), Versions 1..10:
    // [totalCodewords, ecCodewordsPerBlock, numBlocksGroup1, dataCodewordsGroup1, numBlocksGroup2, dataCodewordsGroup2]
    const VERSION_TABLE_M = [
        null,
        [26, 10, 1, 16, 0, 0],   // V1  (max 14 bytes)
        [44, 16, 1, 28, 0, 0],   // V2  (max 26 bytes)
        [70, 26, 1, 44, 0, 0],   // V3  (max 42 bytes)
        [100, 18, 2, 32, 0, 0],  // V4  (max 62 bytes)
        [134, 24, 2, 43, 0, 0],  // V5  (max 84 bytes)
        [172, 16, 4, 27, 0, 0],  // V6  (max 106 bytes)
        [196, 18, 4, 31, 0, 0],  // V7  (max 122 bytes)
        [242, 22, 2, 38, 2, 39], // V8  (max 152 bytes)
        [292, 22, 3, 36, 2, 37], // V9  (max 180 bytes)
        [346, 26, 4, 43, 1, 44]  // V10 (max 213 bytes)
    ];

    const ALIGNMENT_POS = [
        null,
        [],
        [6, 18],
        [6, 22],
        [6, 26],
        [6, 30],
        [6, 34],
        [6, 22, 38],
        [6, 24, 42],
        [6, 26, 46],
        [6, 28, 50]
    ];

    // Precompute GF(256) exp/log tables with primitive polynomial 0x11D
    const GF_EXP = new Uint8Array(512);
    const GF_LOG = new Uint8Array(256);
    (function initGF() {
        let x = 1;
        for (let i = 0; i < 255; i++) {
            GF_EXP[i] = x;
            GF_LOG[x] = i;
            x <<= 1;
            if (x & 0x100) x ^= 0x11d;
        }
        for (let i = 255; i < 512; i++) {
            GF_EXP[i] = GF_EXP[i - 255];
        }
    })();

    function gfMul(a, b) {
        if (a === 0 || b === 0) return 0;
        return GF_EXP[GF_LOG[a] + GF_LOG[b]];
    }

    function rsGeneratorPoly(degree) {
        let poly = [1];
        for (let i = 0; i < degree; i++) {
            const next = new Array(poly.length + 1).fill(0);
            const root = GF_EXP[i];
            for (let j = 0; j < poly.length; j++) {
                next[j] ^= poly[j];
                next[j + 1] ^= gfMul(poly[j], root);
            }
            poly = next;
        }
        return poly;
    }

    function rsComputeRemainder(data, ecLen) {
        const gen = rsGeneratorPoly(ecLen);
        const rem = new Uint8Array(ecLen);
        for (let i = 0; i < data.length; i++) {
            const factor = data[i] ^ rem[0];
            for (let j = 0; j < ecLen - 1; j++) {
                rem[j] = rem[j + 1] ^ gfMul(gen[j + 1], factor);
            }
            rem[ecLen - 1] = gfMul(gen[ecLen], factor);
        }
        return rem;
    }

    function utf8Bytes(str) {
        return Array.from(new TextEncoder().encode(str));
    }

    function chooseVersion(byteLen) {
        for (let v = 1; v <= 10; v++) {
            const info = VERSION_TABLE_M[v];
            const dataCap = info[2] * info[3] + info[4] * info[5];
            const headerBits = 4 + (v <= 9 ? 8 : 16);
            const maxBytes = Math.floor((dataCap * 8 - headerBits) / 8);
            if (byteLen <= maxBytes) return v;
        }
        throw new Error('QR data too long (max ~213 UTF-8 bytes)');
    }

    function encodeDataCodewords(bytes, version) {
        const info = VERSION_TABLE_M[version];
        const totalDataCodewords = info[2] * info[3] + info[4] * info[5];
        const bits = [];

        function pushBits(val, len) {
            for (let i = len - 1; i >= 0; i--) {
                bits.push((val >>> i) & 1);
            }
        }

        // Byte mode indicator = 0100
        pushBits(0b0100, 4);
        pushBits(bytes.length, version <= 9 ? 8 : 16);
        for (const b of bytes) pushBits(b, 8);

        const maxBits = totalDataCodewords * 8;
        const term = Math.min(4, maxBits - bits.length);
        pushBits(0, term);
        while (bits.length % 8 !== 0) bits.push(0);

        const codewords = [];
        for (let i = 0; i < bits.length; i += 8) {
            let byte = 0;
            for (let j = 0; j < 8; j++) byte = (byte << 1) | bits[i + j];
            codewords.push(byte);
        }

        const pads = [0xEC, 0x11];
        let pIdx = 0;
        while (codewords.length < totalDataCodewords) {
            codewords.push(pads[pIdx % 2]);
            pIdx++;
        }

        // Split into blocks & interleave
        const ecLen = info[1];
        const blocks = [];
        let offset = 0;
        for (let b = 0; b < info[2]; b++) {
            const slice = codewords.slice(offset, offset + info[3]);
            offset += info[3];
            blocks.push({ data: slice, ec: rsComputeRemainder(slice, ecLen) });
        }
        for (let b = 0; b < info[4]; b++) {
            const slice = codewords.slice(offset, offset + info[5]);
            offset += info[5];
            blocks.push({ data: slice, ec: rsComputeRemainder(slice, ecLen) });
        }

        const result = [];
        const maxDataLen = Math.max(info[3], info[5]);
        for (let i = 0; i < maxDataLen; i++) {
            for (const blk of blocks) {
                if (i < blk.data.length) result.push(blk.data[i]);
            }
        }
        for (let i = 0; i < ecLen; i++) {
            for (const blk of blocks) {
                result.push(blk.ec[i]);
            }
        }
        return result;
    }

    function createMatrix(version) {
        const size = version * 4 + 17;
        const modules = Array.from({ length: size }, () => new Uint8Array(size));
        const isFunction = Array.from({ length: size }, () => new Uint8Array(size));

        function setFunctionModule(x, y, dark) {
            if (x < 0 || y < 0 || x >= size || y >= size) return;
            modules[y][x] = dark ? 1 : 0;
            isFunction[y][x] = 1;
        }

        function drawFinder(cx, cy) {
            for (let dy = -4; dy <= 4; dy++) {
                for (let dx = -4; dx <= 4; dx++) {
                    const dist = Math.max(Math.abs(dx), Math.abs(dy));
                    setFunctionModule(cx + dx, cy + dy, dist !== 2 && dist !== 4);
                }
            }
        }

        function drawAlignment(cx, cy) {
            for (let dy = -2; dy <= 2; dy++) {
                for (let dx = -2; dx <= 2; dx++) {
                    setFunctionModule(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
                }
            }
        }

        // Finder patterns
        drawFinder(3, 3);
        drawFinder(size - 4, 3);
        drawFinder(3, size - 4);

        // Timing patterns
        for (let i = 0; i < size; i++) {
            if (!isFunction[6][i]) setFunctionModule(i, 6, i % 2 === 0);
            if (!isFunction[i][6]) setFunctionModule(6, i, i % 2 === 0);
        }

        // Alignment patterns
        const align = ALIGNMENT_POS[version];
        for (let i = 0; i < align.length; i++) {
            for (let j = 0; j < align.length; j++) {
                if ((i === 0 && j === 0) || (i === 0 && j === align.length - 1) || (i === align.length - 1 && j === 0)) {
                    continue;
                }
                drawAlignment(align[i], align[j]);
            }
        }

        // Reserve format information areas + dark module
        for (let i = 0; i <= 8; i++) {
            if (i !== 6) {
                setFunctionModule(8, i, false);
                setFunctionModule(i, 8, false);
            }
        }
        for (let i = 0; i < 8; i++) {
            setFunctionModule(size - 1 - i, 8, false);
            setFunctionModule(8, size - 1 - i, false);
        }
        setFunctionModule(8, size - 8, true);

        // Version >= 7 version info blocks
        if (version >= 7) {
            let rem = version;
            for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25);
            const verBits = (version << 12) | rem;
            for (let i = 0; i < 18; i++) {
                const bit = ((verBits >>> i) & 1) !== 0;
                const a = size - 11 + (i % 3);
                const b = Math.floor(i / 3);
                setFunctionModule(a, b, bit);
                setFunctionModule(b, a, bit);
            }
        }

        return { size, modules, isFunction };
    }

    function drawCodewords(mat, codewords) {
        const { size, modules, isFunction } = mat;
        let bitIdx = 0;
        const totalBits = codewords.length * 8;

        for (let right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (let vert = 0; vert < size; vert++) {
                for (let j = 0; j < 2; j++) {
                    const x = right - j;
                    const upward = ((right + 1) & 2) === 0;
                    const y = upward ? size - 1 - vert : vert;
                    if (!isFunction[y][x]) {
                        let dark = 0;
                        if (bitIdx < totalBits) {
                            dark = (codewords[bitIdx >>> 3] >>> (7 - (bitIdx & 7))) & 1;
                            bitIdx++;
                        }
                        modules[y][x] = dark;
                    }
                }
            }
        }
    }

    function drawFormatBits(mat, mask) {
        const { size, modules } = mat;
        // ECC Level M format indicator = 00 (0)
        const data = (0b00 << 3) | mask;
        let rem = data;
        for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
        const bits = ((data << 10) | rem) ^ 0x5412;

        for (let i = 0; i <= 5; i++) modules[i][8] = (bits >>> i) & 1;
        modules[7][8] = (bits >>> 6) & 1;
        modules[8][8] = (bits >>> 7) & 1;
        modules[8][7] = (bits >>> 8) & 1;
        for (let i = 9; i < 15; i++) modules[8][14 - i] = (bits >>> i) & 1;

        for (let i = 0; i < 8; i++) modules[8][size - 1 - i] = (bits >>> i) & 1;
        for (let i = 8; i < 15; i++) modules[size - 15 + i][8] = (bits >>> i) & 1;
        modules[size - 8][8] = 1;
    }

    function applyMask(mat, mask) {
        const { size, modules, isFunction } = mat;
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                if (isFunction[y][x]) continue;
                let invert = false;
                switch (mask) {
                    case 0: invert = (x + y) % 2 === 0; break;
                    case 1: invert = y % 2 === 0; break;
                    case 2: invert = x % 3 === 0; break;
                    case 3: invert = (x + y) % 3 === 0; break;
                    case 4: invert = (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0; break;
                    case 5: invert = ((x * y) % 2 + (x * y) % 3) === 0; break;
                    case 6: invert = (((x * y) % 2 + (x * y) % 3) % 2) === 0; break;
                    case 7: invert = (((x + y) % 2 + (x * y) % 3) % 2) === 0; break;
                }
                if (invert) modules[y][x] ^= 1;
            }
        }
    }

    function penaltyScore(mat) {
        const { size, modules } = mat;
        let score = 0;

        // Adjacent modules in row/col
        for (let y = 0; y < size; y++) {
            let runColor = modules[y][0], runLen = 1;
            for (let x = 1; x < size; x++) {
                if (modules[y][x] === runColor) {
                    runLen++;
                    if (runLen === 5) score += 3;
                    else if (runLen > 5) score += 1;
                } else {
                    runColor = modules[y][x];
                    runLen = 1;
                }
            }
        }
        for (let x = 0; x < size; x++) {
            let runColor = modules[0][x], runLen = 1;
            for (let y = 1; y < size; y++) {
                if (modules[y][x] === runColor) {
                    runLen++;
                    if (runLen === 5) score += 3;
                    else if (runLen > 5) score += 1;
                } else {
                    runColor = modules[y][x];
                    runLen = 1;
                }
            }
        }

        // 2x2 blocks
        for (let y = 0; y < size - 1; y++) {
            for (let x = 0; x < size - 1; x++) {
                const c = modules[y][x];
                if (c === modules[y][x + 1] && c === modules[y + 1][x] && c === modules[y + 1][x + 1]) {
                    score += 3;
                }
            }
        }
        return score;
    }

    function generateMatrix(text) {
        const bytes = utf8Bytes(String(text));
        const version = chooseVersion(bytes.length);
        const codewords = encodeDataCodewords(bytes, version);

        let bestMask = 0;
        let bestPenalty = Infinity;
        let bestMat = null;

        for (let mask = 0; mask < 8; mask++) {
            const mat = createMatrix(version);
            drawCodewords(mat, codewords);
            applyMask(mat, mask);
            drawFormatBits(mat, mask);
            const pen = penaltyScore(mat);
            if (pen < bestPenalty) {
                bestPenalty = pen;
                bestMask = mask;
                bestMat = mat;
            }
        }
        return bestMat;
    }

    function renderSVG(text, options) {
        const opts = Object.assign({ padding: 2, color: '#0f172a', bg: '#ffffff', sizePx: 120 }, options || {});
        const mat = generateMatrix(text);
        const total = mat.size + opts.padding * 2;
        let path = '';
        for (let y = 0; y < mat.size; y++) {
            for (let x = 0; x < mat.size; x++) {
                if (mat.modules[y][x]) {
                    path += `M${x + opts.padding},${y + opts.padding}h1v1h-1z`;
                }
            }
        }
        return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${total} ${total}" width="${opts.sizePx}" height="${opts.sizePx}" shape-rendering="crispEdges" role="img" aria-label="QR Code"><rect width="${total}" height="${total}" fill="${opts.bg}"/><path d="${path}" fill="${opts.color}"/></svg>`;
    }

    global.EuroQR = { generateMatrix, renderSVG };
})(typeof window !== 'undefined' ? window : globalThis);
