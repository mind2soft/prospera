import { PNG } from 'pngjs';

/** @param {Buffer} image @param {{x:number,y:number,width:number,height:number}} rect */
export function cropHelpImage(image, { x, y, width, height }) {
    const original = PNG.sync.read(image);
    const crop = new PNG({ width, height });
    PNG.bitblt(original, crop, x, y, width, height, 0, 0);
    return PNG.sync.write(crop);
}

/** Compare reruns without treating tiny Chromium edge rounding as a UI change. */
export function matchesHelpCrop(approved, current) {
    const a = PNG.sync.read(approved);
    const b = PNG.sync.read(current);
    if (a.width !== b.width || a.height !== b.height) return false;
    let roundedPixels = 0;
    for (let i = 0; i < a.data.length; i += 4) {
        let changed = false;
        for (let channel = 0; channel < 4; channel++) {
            const delta = Math.abs(a.data[i + channel] - b.data[i + channel]);
            if (delta > 1) return false;
            changed ||= delta === 1;
        }
        if (changed && ++roundedPixels > 16) return false;
    }
    return true;
}
