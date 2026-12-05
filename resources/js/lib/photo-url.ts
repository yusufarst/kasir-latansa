/** Product photo URLs by content hash (COMMON-STANDARD §3.7): -card for the catalog grid, -thumb for rows. */
export const cardUrl = (sha: string): string => `/media/products/${sha}-card.webp`;
export const thumbUrl = (sha: string): string => `/media/products/${sha}-thumb.webp`;
