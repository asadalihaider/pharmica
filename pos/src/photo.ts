// The My profile photo (PRM-1; Q-131, Q-149): the picked image is cropped to its centred square
// and compressed until it is at most 204800 bytes, the most the server keeps. The crop and the
// quality steps are plain code; the browser's image decoding and canvas only encode.

/** The largest photo the server keeps (users.photo, Q-131). */
export const MAX_PHOTO_BYTES = 204_800;

export type Crop = { x: number; y: number; size: number };

/** JPEG qualities tried in turn, from high to low. */
const QUALITIES = [0.92, 0.85, 0.75, 0.65, 0.55, 0.45, 0.35, 0.25];

/** The largest centred square of an image, its corner rounded down. */
export function centreSquare(image: { width: number; height: number }): Crop {
  const size = Math.min(image.width, image.height);
  return { x: Math.floor((image.width - size) / 2), y: Math.floor((image.height - size) / 2), size };
}

/**
 * The centred square of `image`, encoded at a falling quality until it fits in MAX_PHOTO_BYTES.
 * Rejects when even the lowest quality is too big, so nothing too big is ever sent.
 */
export async function squarePhoto(
  image: { width: number; height: number },
  encode: (crop: Crop, quality: number) => Promise<Uint8Array>,
): Promise<Uint8Array> {
  const crop = centreSquare(image);
  for (const quality of QUALITIES) {
    const bytes = await encode(crop, quality);
    if (bytes.length <= MAX_PHOTO_BYTES) return bytes;
  }
  throw new Error("photo_too_large");
}

/** Longest side of the encoded square; a counter avatar needs no more. */
const MAX_SIDE = 512;

/** A picked file as a square JPEG at most MAX_PHOTO_BYTES, using the browser's canvas. */
export async function photoFromFile(file: Blob): Promise<Uint8Array> {
  const bitmap = await createImageBitmap(file);
  try {
    return await squarePhoto(bitmap, async (crop, quality) => {
      const side = Math.min(crop.size, MAX_SIDE);
      const canvas = document.createElement("canvas");
      canvas.width = side;
      canvas.height = side;
      const ctx = canvas.getContext("2d");
      if (!ctx) throw new Error("no canvas");
      ctx.drawImage(bitmap, crop.x, crop.y, crop.size, crop.size, 0, 0, side, side);
      const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", quality));
      if (!blob) throw new Error("not encoded");
      return new Uint8Array(await blob.arrayBuffer());
    });
  } finally {
    bitmap.close();
  }
}

/** Bytes as unpadded base64url, as `/users/profile` and `/sync/state` carry photos. */
export function toBase64Url(bytes: Uint8Array): string {
  let binary = "";
  for (const b of bytes) binary += String.fromCharCode(b);
  return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

/** A base64url photo as a data URL for an <img>; JPEG or PNG by its first bytes. */
export function photoSrc(photo: string): string {
  const b64 = photo.replace(/-/g, "+").replace(/_/g, "/");
  const padded = b64 + "=".repeat((4 - (b64.length % 4)) % 4);
  const type = padded.startsWith("iVBOR") ? "image/png" : "image/jpeg";
  return `data:${type};base64,${padded}`;
}
