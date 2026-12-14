---
description: Expo Router boundaries and route wrapper pattern
globs: mobile-app/app/**/*.tsx
alwaysApply: false
---

# Expo Router Boundaries

- Keep `app/` for routes and `_layout` files only.
- Do not place reusable UI, hooks, or services in `app/`.
- Put reusable code in `src/` (for example `src/features`, `src/ui`, `src/utils`).
- For complex screens, keep route files thin and render a screen component exported from its feature folder, `src/features/<feature>/`.

## Route wrapper pattern

```tsx
import { HomeScreen } from '@/src/features/home';

export default function IndexRoute() {
  return <HomeScreen />;
}
```

## Notes

- Keep route-level concerns in routes (params, redirects, guards).
- Keep business logic and UI composition in feature or screen modules.
