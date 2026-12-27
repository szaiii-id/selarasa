export const navigateFallbackDenylist = [
  /^\/pay(\/|$)/,
  /^\/api\//,
  /^\/sanctum\//,
  /^\/api-test\//,
];

export const navigateFallbackAllowlist = [/^(?!\/(?:pay|api|sanctum|api-test)(?:\/|$)).*/];
