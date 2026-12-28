export const navigateFallbackDenylist = [
  /^\/pay(\/|$)/,
  /^\/api\//,
  /^\/sanctum\//,
  /^\/api-test\//,
  /^\/storage(\/|$)/,
];

export const navigateFallbackAllowlist = [
  /^(?!\/(?:pay|api|sanctum|api-test|storage)(?:\/|$)).*/,
];

export const productImageCachePattern = /^\/storage\/products\//;
