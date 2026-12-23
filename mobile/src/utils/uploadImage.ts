import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';

/** A file part for FormData in React Native. */
export interface UploadFile {
  uri: string;
  name: string;
  type: string;
}

interface PickedAsset {
  uri: string;
  width?: number;
  height?: number;
  type?: string | null; // 'image' | 'video' | ...
  mimeType?: string | null;
  fileName?: string | null;
}

const MAX_SIDE = 1600;

/** Multipart uploads on mobile data need longer than the API's default timeout. */
export const UPLOAD_TIMEOUT_MS = 120_000;

/**
 * Turn a picked photo into a JPEG at most 1600px on its longest side, so
 * uploads are small and fast on mobile data. Videos and other files pass
 * through unchanged.
 */
export async function prepareUpload(asset: PickedAsset, baseName = 'upload'): Promise<UploadFile> {
  const isImage = (asset.type ?? 'image') === 'image' && !(asset.mimeType ?? '').startsWith('video/');
  if (!isImage) {
    const ext = asset.fileName?.split('.').pop() ?? 'mp4';
    return { uri: asset.uri, name: asset.fileName ?? `${baseName}.${ext}`, type: asset.mimeType ?? 'video/mp4' };
  }

  const context = ImageManipulator.manipulate(asset.uri);
  const width = asset.width ?? 0;
  const height = asset.height ?? 0;
  if (Math.max(width, height) > MAX_SIDE) {
    // Resize by the longer side; the other side keeps the aspect ratio
    context.resize(width >= height ? { width: MAX_SIDE } : { height: MAX_SIDE });
  }
  const image = await context.renderAsync();
  const result = await image.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });

  return { uri: result.uri, name: `${baseName}.jpg`, type: 'image/jpeg' };
}
