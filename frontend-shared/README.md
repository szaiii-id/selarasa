# frontend-shared

Source-level code shared by `frontend-pos` and `frontend-back-office`.

- No build step and no npm workspace: each app compiles this folder through the
  `@shared` Vite/tsconfig alias.
- Only app-agnostic code belongs here (utilities, types, composables, and
  components that are byte-identical between the two apps).
- Never import app-specific code from here. Dependency direction is app → shared.

Layout:

```text
src/
  components/   shared Vue components
  composables/  shared Vue composables
  http/         shared HTTP client factory
  layouts/      shared layout components
  types/        shared TypeScript types
  utils/        shared pure utilities
```
