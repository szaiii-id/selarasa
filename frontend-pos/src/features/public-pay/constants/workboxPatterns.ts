export const navigateFallbackDenylist = [
  /^\/pay(\/|$)/,
  /^\/order(\/|$)/,
  /^\/api\//,
  /^\/sanctum\//,
  /^\/api-test\//,
  /^\/storage(\/|$)/,
];

export const navigateFallbackAllowlist = [
  /^(?!\/(?:pay|order|api|sanctum|api-test|storage)(?:\/|$)).*/,
];
