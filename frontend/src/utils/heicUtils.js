import { __, sprintf } from '../i18n';

export const HEIC_ACCEPT = '.heic,.heif,image/heic,image/heif,image/heic-sequence,image/heif-sequence';
export const IMAGE_VIDEO_ACCEPT = `image/*,video/*,${HEIC_ACCEPT}`;
// What the upload endpoint takes; `image/*` would also offer SVG and others.
export const UPLOAD_ACCEPT = `image/jpeg,image/png,image/gif,image/webp,video/mp4,video/quicktime,video/webm,video/x-msvideo,${HEIC_ACCEPT}`;

const HEIC_EXTENSION_PATTERN = /\.(heic|heif)$/i;
const HEIC_MIME_PATTERN = /^image\/(x-)?hei[cf](-sequence)?$/i;

export const isHeicFile = (file) => {
    if (!file) return false;
    const type = String(file.type || '').trim();
    const name = String(file.name || '').trim();
    return HEIC_MIME_PATTERN.test(type) || HEIC_EXTENSION_PATTERN.test(name);
};

export const getHeicConversionErrorMessage = (file) => {
    if (!file?.name) return __('This iPhone photo could not be converted from HEIC. Please export it as JPEG or set iPhone Camera > Formats > Most Compatible.');
    /* translators: %s: name of the file */
    return sprintf(__('%s could not be converted from HEIC. Please export it as JPEG or set iPhone Camera > Formats > Most Compatible.'), file.name);
};

const getJpegName = (file) => {
    const name = file?.name || `iphone-photo-${Date.now()}.jpg`;
    if (HEIC_EXTENSION_PATTERN.test(name)) {
        return name.replace(HEIC_EXTENSION_PATTERN, '.jpg');
    }
    return `${name}.jpg`;
};

export const convertHeicToJpeg = async (file, quality = 0.86) => {
    if (!isHeicFile(file)) return file;

    try {
        const module = await import('heic2any');
        const heic2any = module.default || module;
        const converted = await heic2any({
            blob: file,
            toType: 'image/jpeg',
            quality
        });
        const jpegBlob = Array.isArray(converted) ? converted[0] : converted;

        if (!jpegBlob) {
            throw new Error(__('HEIC conversion returned an empty result.'));
        }

        return new File([jpegBlob], getJpegName(file), {
            type: 'image/jpeg',
            lastModified: file.lastModified || Date.now()
        });
    } catch (error) {
        const message = getHeicConversionErrorMessage(file);
        const wrappedError = new Error(message);
        wrappedError.cause = error;
        throw wrappedError;
    }
};
