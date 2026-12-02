# portal/resources/js — React SPA

React 19 + TypeScript + Vite 8 + Tailwind CSS v4 + TanStack Query v5 + React Router v7 + axios.
`app.tsx` mounts the app into `#app` from [../views/app.blade.php](../views/app.blade.php), which is
loaded through the `@vite` directive.

## Build & type-check

```bash
npm run dev     # Vite dev server with HMR (laravel-vite-plugin)
npm run build   # -> portal/public/build (git-ignored, rebuilt by the bundle script)
npx tsc --noEmit
```

`npm run build` runs `vite build` only — it does **not** type-check, so run `npx tsc --noEmit` before
finishing a change. The `@/*` → `resources/js/*` path alias exists in `tsconfig.json`, but existing code
uses relative imports; match the surrounding file.

**Two entry points.** `vite.config.js` builds `resources/js/app.tsx` (tenant SPA →
`views/app.blade.php`) and `resources/js/admin.tsx` (master panel → `views/admin.blade.php`). Both are
type-checked by the same `tsc` run. The admin bundle imports the shared `components/ui`, `lib/api`,
`lib/format` and `lib/theme` rather than duplicating them, but owns its own `admin/lib/*` auth, status
and layout — keep the two panels visually distinct (the master panel uses a `bg-plate` top bar, not the
tenant's left rail).

## Data layer

- [bootstrap.ts](bootstrap.ts) — the single axios instance: `withCredentials`, `withXSRFToken`,
  `baseURL: '/'`, plus `getCsrfCookie()` which GETs `/sanctum/csrf-cookie`. Auth calls must await it first
  (the CSRF token is needed for the login/register POSTs).
- [lib/api.ts](lib/api.ts) — `apiGet`, `apiPost`, `apiPut`, `apiPatch`, `apiDelete`, all rooted at `/api`,
  plus `errMsg(error)` which unwraps Laravel validation errors for display.
- [lib/auth.tsx](lib/auth.tsx) — `AuthProvider` + `useAuth()` (`user`, `loading`, `login`, `register`,
  `logout`, `refresh`) and `can()`. `AuthUser.role` is `'admin' | 'manager' | 'staff'`; format money with
  `user.organization.currency`.
- Routing: `app.tsx` defines `<Routes>`. The marketing page owns `/`, the product owns `/app/*` behind
  `<Protected />`, and every legacy app path redirects to its `/app` equivalent. `SetupGate` renders the
  wizard while `/setup/status` reports the app is not installed.

## UI conventions

- Primitives live in [components/ui/](components/ui/): `index.tsx` holds the controls, `DataTable.tsx` the
  responsive table, `States.tsx` the loading/error/empty frames. The exported surface is `Badge`, `Button`,
  `Input`, `Textarea`, `Select`, `Checkbox`, `Switch`, `Card`, `StatCard`, `Spinner`, `FullPageSpinner`,
  `Skeleton`, `Modal`, `PageHeader`, `Table`, `Td`, `Pagination`, `EmptyState`, `Flash`, `Tabs`, `Tooltip`,
  `Progress`, `Avatar`. Add a variant there rather than restyling a control ad hoc.
- Style with the design-token utilities only: `bg-surface`, `bg-surface-raised`, `bg-surface-sunken`,
  `border-line`, `border-line-strong`, `text-ink`, `text-ink-muted`, `text-ink-subtle`, `text-figure`,
  `bg-plate`, `bg-brand-600`, and the `brand-50..950` / `accent-50..950` scales. A literal hex, an arbitrary
  radius or a shadow in a component is a bug: every colour resolves through `resources/css/tokens.css`.
  Radii are zero by design — depth is expressed as borders.
- Figures, SKUs, balances and timestamps use `font-mono` with the `sp-figure` / `sp-code` shell classes;
  text uses `font-sans`. Both faces are loaded through the Bun:vy font helper in `vite.config.js`.
- Business-state colour comes from [lib/status.ts](lib/status.ts) only — `statusTone`, `reservationTone`,
  `movementMeta`, `syncMeta`, `riskTone`, `urgencyTone`, `roleTone`. Do not write a local status→colour map.
- Format values through [lib/format.ts](lib/format.ts): `money(value, currency)`, `number(value, digits)`,
  `compact(value)`, `date()`, `dateTime()`.

## Page pattern (copy an existing page such as `pages/Items.tsx`)

1. Declare a local `interface` for the API shape — snake_case, exactly as the controller's `payload()` emits.
2. Fetch with `useQuery({ queryKey: ['items', page, search], queryFn: () => apiGet<T>('/items', {...}) })`.
3. Mutate with `useMutation`, then `queryClient.invalidateQueries({ queryKey: ['items'] })`; surface errors
   with `errMsg(e)`.
4. Use local `flash` / `error` state with `<Flash>`, `<Modal>` for create/edit forms and
   `<Pagination meta={...}>` for paged lists. Paged tables use `DataTable` from `components/ui/DataTable`.
5. [layouts/AppLayout.tsx](layouts/AppLayout.tsx) owns the `nav` array (note the `adminOnly` flag) — a new
   page must be registered there **and** as a `<Route>` in `app.tsx` under the `/app` route.

## Adding a feature end-to-end

1. Backend: controller action + `routes/api.php` entry with the matching `role:` middleware
   (see [../../routes/AGENTS.md](../../routes/AGENTS.md)).
2. Frontend: page component → route in `app.tsx` → nav entry in `Layout.tsx`.
3. Verify: `npx tsc --noEmit` and `npm run build`, then exercise the flow in the browser.
