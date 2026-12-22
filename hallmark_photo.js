/* ══════════════════════════════════════════════════════════════════════════
   Hallmark photo processing (shared by create_hallmark_report.php and
   edit_customer_report_form.php)

   Every hallmark photo is stored as a 1:1 square JPEG:
     • 1080 × 1080 px, JPEG quality 92 % (steps down only if needed to stay ≤ 500 KB)
     • Webcam  → centre square of the frame (what you see in the square preview)
     • Upload  → whole photo placed on a white square (nothing is cropped off)
   ══════════════════════════════════════════════════════════════════════════ */
const HM_PHOTO = {
    size:       1080,          // output width = height (px)
    quality:    0.92,          // starting JPEG quality
    minQuality: 0.70,          // never go below this when fitting under maxBytes
    maxBytes:   500 * 1024,    // server limit is the same (500 KB)
    types:      ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'],
};

function hmLoadImageFile(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload  = () => { URL.revokeObjectURL(url); resolve(img); };
        img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('Could not read the image file.')); };
        img.src = url;
    });
}

// Draws (src, sx, sy, sw, sh) into a dw × dh box, halving in steps when shrinking a lot —
// a single big downscale looks jagged; stepping keeps fine ornament detail smooth.
function hmResample(src, sx, sy, sw, sh, dw, dh) {
    let cur = document.createElement('canvas');
    cur.width = sw; cur.height = sh;
    cur.getContext('2d').drawImage(src, sx, sy, sw, sh, 0, 0, sw, sh);

    while (cur.width / 2 >= dw && cur.height / 2 >= dh) {
        const half = document.createElement('canvas');
        half.width  = Math.round(cur.width / 2);
        half.height = Math.round(cur.height / 2);
        const hctx = half.getContext('2d');
        hctx.imageSmoothingEnabled = true;
        hctx.imageSmoothingQuality = 'high';
        hctx.drawImage(cur, 0, 0, half.width, half.height);
        cur = half;
    }
    const out = document.createElement('canvas');
    out.width = dw; out.height = dh;
    const octx = out.getContext('2d');
    octx.imageSmoothingEnabled = true;
    octx.imageSmoothingQuality = 'high';
    octx.drawImage(cur, 0, 0, dw, dh);
    return out;
}

function hmCanvasToBlob(canvas, quality) {
    return new Promise(res => canvas.toBlob(res, 'image/jpeg', quality));
}

// JPEG at 92 %; if somehow over 500 KB, step quality down (never below 70 %)
async function hmEncode(canvas) {
    for (let q = HM_PHOTO.quality; q >= HM_PHOTO.minQuality - 0.001; q -= 0.04) {
        const blob = await hmCanvasToBlob(canvas, q);
        if (!blob) break;
        if (blob.size <= HM_PHOTO.maxBytes) return blob;
    }
    throw new Error('Photo could not be saved under 500 KB. Please try another photo.');
}

function hmBlobToFile(blob, prefix) {
    return new File([blob], `${prefix}_${Date.now()}.jpg`, { type: 'image/jpeg' });
}

// Upload: fit the whole photo inside a white 1080 square (no cropping)
async function hmFileToSquareJpeg(file) {
    if (!HM_PHOTO.types.includes(file.type)) {
        throw new Error('Only JPG, PNG, or WEBP images are allowed.');
    }
    const img = await hmLoadImageFile(file);
    const S = HM_PHOTO.size;
    const scale = Math.min(S / img.naturalWidth, S / img.naturalHeight);
    const dw = Math.max(1, Math.round(img.naturalWidth * scale));
    const dh = Math.max(1, Math.round(img.naturalHeight * scale));
    const fitted = hmResample(img, 0, 0, img.naturalWidth, img.naturalHeight, dw, dh);

    const square = document.createElement('canvas');
    square.width = S; square.height = S;
    const ctx = square.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, S, S);
    ctx.drawImage(fitted, Math.round((S - dw) / 2), Math.round((S - dh) / 2));

    return hmBlobToFile(await hmEncode(square), 'hallmark');
}

// Webcam: keep the centre square of the current video frame
async function hmVideoToSquareJpeg(video) {
    const vw = video.videoWidth, vh = video.videoHeight;
    if (!vw || !vh) throw new Error('Camera is still starting up — please wait a moment and try again.');
    const side = Math.min(vw, vh);
    const square = hmResample(video, Math.round((vw - side) / 2), Math.round((vh - side) / 2), side, side,
                              HM_PHOTO.size, HM_PHOTO.size);
    return hmBlobToFile(await hmEncode(square), 'webcam');
}

// Camera constraints: ask for Full HD so the 1080 centre square has real detail
const HM_CAMERA_CONSTRAINTS = {
    video: { width: { ideal: 1920 }, height: { ideal: 1080 } },
    audio: false,
};
