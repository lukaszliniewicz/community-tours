import { getApiConfig } from '../../api/client.js';
import { __ } from '../../i18n';

const drawScaled = (image, width, height) => {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    canvas.getContext('2d').drawImage(image, 0, 0, width, height);
    return canvas;
};

const loadImage = (blob) => new Promise((resolve, reject) => {
    const url = URL.createObjectURL(blob);
    const image = new Image();
    image.onload = () => {
        URL.revokeObjectURL(url);
        resolve(image);
    };
    image.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error(__('This picture could not be opened. The file may be damaged.')));
    };
    image.src = url;
});

const scaled = async (blob, maxSide) => {
    const image = await loadImage(blob);
    const scale = Math.min(1, maxSide / Math.max(image.naturalWidth, image.naturalHeight));
    return {
        image,
        canvas: drawScaled(
            image,
            Math.max(1, Math.round(image.naturalWidth * scale)),
            Math.max(1, Math.round(image.naturalHeight * scale))
        )
    };
};

/** A small preview, kept in the draft, plus the picture's real size. */
export const readPicture = async (file) => {
    const { image, canvas } = await scaled(file, 150);
    return {
        thumbnail: canvas.toDataURL('image/jpeg', 0.55),
        width: image.naturalWidth,
        height: image.naturalHeight
    };
};

/**
 * Uploaded photos that are not in a story yet are private, and an <img> tag
 * cannot send the login header, so fetch them with it.
 */
export const fetchPrivateMedia = async (url) => {
    const { nonce } = getApiConfig();
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: nonce ? { 'X-WP-Nonce': nonce } : {}
    });
    if (!response.ok) throw new Error(__('The photo could not be loaded.'));
    return response.blob();
};

/** A screen-sized copy of the real photo for the annotator. */
export const createAnnotationSource = async (file) => {
    const source = file.file || await fetchPrivateMedia(file.uploadedMedia?.large_url || file.uploadedMedia?.url);
    const { canvas } = await scaled(source, 1600);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.85));
    return URL.createObjectURL(blob);
};
