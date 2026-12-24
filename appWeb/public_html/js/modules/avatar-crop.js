/**
 * iHymns — Choosing and cropping a profile photo (#2300 W11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the person picks a picture, slides "zoom" and "move" until the circle shows what they want,
 * and we cut that square out and send it as a 512 pixel JPEG. This file does the arithmetic (pure,
 * so it can be tested) and the drawing. The server checks and redraws the picture again regardless:
 * nothing here is trusted. The checks here only save a pointless upload.
 */

export const AVATAR_ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
/** 5 MB: the same limit the server enforces (USER_AVATAR_PHOTO_MAX_BYTES). */
export const AVATAR_MAX_BYTES = 5 * 1024 * 1024;
/** The cut-out is this many pixels square (USER_AVATAR_PHOTO_SIZE on the server). */
export const AVATAR_OUTPUT_SIZE = 512;

/**
 * Say why a chosen file cannot be used, or '' if it can. Looks only at the file's stated type and size
 * (nothing is decoded here).
 *
 * @param {{type?:string,size?:number}} file
 * @returns {string}
 */
export function avatarFileProblem(file) {
    if (!file || !AVATAR_ACCEPTED_TYPES.includes(file.type)) return 'Please choose a JPEG, PNG or WebP picture.';
    if (!(file.size > 0)) return 'That file is empty.';
    if (file.size > AVATAR_MAX_BYTES) return 'That picture is larger than 5 MB. Please choose a smaller one.';
    return '';
}

/**
 * The square to cut out of the picture.
 *
 * @param {number} width  picture width
 * @param {number} height picture height
 * @param {number} zoom   1 (the whole short side) up to 3 (a third of it)
 * @param {number} panX   0 (left) to 1 (right)
 * @param {number} panY   0 (top) to 1 (bottom)
 * @returns {{sx:number,sy:number,side:number}}
 */
export function cropRect(width, height, zoom, panX, panY) {
    const z = Math.min(3, Math.max(1, Number(zoom) || 1));
    const px = Math.min(1, Math.max(0, Number.isFinite(Number(panX)) ? Number(panX) : 0.5));
    const py = Math.min(1, Math.max(0, Number.isFinite(Number(panY)) ? Number(panY) : 0.5));
    const side = Math.max(1, Math.min(width, height) / z);
    return { sx: (width - side) * px, sy: (height - side) * py, side };
}

/**
 * Draw the chosen square onto a canvas of the given size.
 *
 * @param {HTMLCanvasElement} canvas
 * @param {CanvasImageSource & {width?:number,height?:number,naturalWidth?:number,naturalHeight?:number}} img
 * @param {{sx:number,sy:number,side:number}} rect
 */
export function drawCrop(canvas, img, rect) {
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, rect.sx, rect.sy, rect.side, rect.side, 0, 0, canvas.width, canvas.height);
}

/** Cut the chosen square out as a 512 pixel JPEG file. */
export function cropToBlob(img, rect) {
    const out = document.createElement('canvas');
    out.width = AVATAR_OUTPUT_SIZE;
    out.height = AVATAR_OUTPUT_SIZE;
    drawCrop(out, img, rect);
    return new Promise((resolve, reject) => {
        out.toBlob(b => (b ? resolve(b) : reject(new Error('Could not prepare the picture.'))), 'image/jpeg', 0.9);
    });
}

/** Read a chosen file into something that can be drawn. */
export function loadImage(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => { URL.revokeObjectURL(url); resolve(img); };
        img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('That file is not a picture this browser can open.')); };
        img.src = url;
    });
}
