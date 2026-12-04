# DocuNest Design System: "Navy & Orange"

The visual language for DocuNest, the Barangay Mahayahay records system.
Read this before adding a page, a component, or a color.

**Where it lives**

| File | What it holds |
|---|---|
| `assets/css/theme.css` | Every color, font size, spacing step, radius, shadow and motion value. **The only file that defines colors.** |
| `assets/css/style.css` | Admin components (sidebar, topbar, cards, tables, forms, buttons…), built on the theme. |
| `assets/css/public.css` | Public portal and sign-in pages, built on the same theme. |
| `assets/css/dashboard.css` | Dashboard-only components, scoped under `.dash`. |

To rebrand, change the values in `theme.css`. Nothing else should need to change.

---

## 1. Principles

1. **Readable first.** Text is large enough and dark enough for older staff on older monitors. Main text meets WCAG AAA contrast (7:1); everything else meets AA (4.5:1).
2. **One palette, light only.** Cool mist canvas, white cards, navy for actions, orange for what is active or needs attention. No rainbow dashboards, no decorative clutter.
3. **Obvious actions.** Anything clickable looks clickable, is at least 44px tall, and says what it does in words.
4. **Never color alone.** Status, trends and errors always carry text or an icon as well as a color, so they work in grayscale and for color-blind users.
5. **Generous space.** Give elements room. A crowded screen is harder to use than a long one.
6. **Live, not noisy.** Numbers update on their own; only genuinely new work interrupts, with one toast and one clear action.

---

## 2. Color

**Navy & Orange, light only** (since 2026-10-02; the earlier dark "glass" mode and its top-bar toggle were removed). Every page uses the same tokens from `assets/css/theme.css`: the admin panel through `:root`, and the public portal through `html[data-theme="portal"]`, which only changes fonts and shape.

### Brand palette

| Name | Hex | Used as-is for | Text-safe step |
|---|---|---|---|
| Navy Blue | `#1E3A8A` | Primary buttons, links, sidebar, info, focus ring | n/a: white on navy is 10.4:1 |
| Orange | `#F97316` | Active sidebar marker and icon, sidebar badges, tab glow, hero button, chart highlight | `#C2410C` (`--orange-text`, `--accent-bright`) for orange text and focus outlines (5.2:1). Text **on** orange is `#1E293B` (5.2:1), never white (2.8:1) |
| Canvas (replaces Light Background `#FEF3E6`) | `#F3F6FB` cool mist | Page canvas, under faint orange/navy light and a navy dot grid | n/a |
| Card White | `#FFFFFF` | Cards, dialogs, inputs | n/a |
| Text | `#334155` | Body text (`--text-primary`) | n/a: 9.6:1 on canvas |
| Secondary | `#64748B` | Placeholders and captions on white (`--text-faint`) | `#56657A` (`--text-muted`) for secondary text, since `#64748B` is 4.4:1 on canvas |
| Success | `#16A34A` | Dots, icons, progress (`--success-solid`) | `#15803D` for buttons (white 5.0:1), `#166534` for text on `#DCFCE7` |
| Danger | `#DC2626` | Danger buttons (white 4.8:1), fills | `#B91C1C` for text on `#FEF2F2` |

### Key tokens

| Token | Value | Use for |
|---|---|---|
| `--bg-body` | `#F3F6FB` mist + `--canvas-glow` (orange light top-right, navy light bottom-left, 22px navy dot grid fading out by 640px; sized by `--canvas-size`, `--canvas-repeat`) | The canvas, admin and portal |
| `--bg-card` / `--surface-solid` | `#FFFFFF` | Cards, menus, dialogs, toasts |
| `--primary` | `#1E3A8A` (hover `#172F72`, pressed `#11255C`) | Primary buttons, links, active tab text |
| `--on-primary` | `#FFFFFF` | Text on navy |
| `--orange` / `--on-orange` | `#F97316` / `#1E293B` | Orange fills / text on them |
| `--text-heading` / `-primary` / `-muted` / `-faint` | `#1E293B` / `#334155` / `#56657A` / `#64748B` | 13.4 / 9.5 / 5.4 : 1 on canvas; faint is 4.8:1 on white (placeholders only) |
| `--border` / `--border-strong` | `#E3E8F2` / `#7C8799` | Dividers / form-field edges (3.6:1 on white) |
| `--sidebar-bg` | `#1E3A8A` navy, text `#E6ECFA` (9.0:1), muted `#BFCBEA` (6.4:1) | Sidebar, always navy |
| `--focus-ring` | 2px white + 2px navy | Every focusable control |

The sidebar, the dashboard welcome banner, the print toolbars and resident-pass headers are navy. The hero's main button is orange with dark slate text.

### Status colors

Each status has `--x` (solid), `--x-fg` (text), `--x-bg` (tint) and `--x-border`. Every text-on-tint pair is at least 4.5:1.

| Status | Means |
|---|---|
| Success (green) | Approved, active, released, saved |
| Warning (amber) | Pending, waiting, needs review |
| Danger (red) | Rejected, error, delete, overdue |
| Info (navy) | Neutral notices, staff role |
| Neutral (slate) | Draft, archived, inactive |

### Charts

Colors come from `--chart-1` … `--chart-6` through `window.CHART_PALETTE`: navy `#2F52B8`, orange `#E06410`, teal `#0B8C80`, violet `#8155E0`, pink `#C8478F`, ochre `#A07A12`. This set passes the colorblind-separation, lightness and 3:1 checks on white; brand navy itself is too dark to tell apart as a chart mark. Never hard-code chart colors. The GIS density scale is navy, light to dark (`#DBE4F7` → `#1E3A8A`).
Put the exact numbers next to every chart, and give each `<canvas>` a `role="img"` and an `aria-label` summary.

### Using these colors in Tailwind

DocuNest is styled with Bootstrap and `theme.css`, not Tailwind. If a Tailwind build is added later, point its colors at the CSS variables:

```js
// tailwind.config.js
module.exports = {
  theme: {
    extend: {
      colors: {
        canvas:  'var(--bg-body)',
        surface: { DEFAULT: 'var(--bg-card)', solid: 'var(--surface-solid)' },
        primary: { DEFAULT: 'var(--primary)', on: 'var(--on-primary)', light: 'var(--primary-light)', border: 'var(--primary-border)' },
        orange:  { DEFAULT: 'var(--orange)', text: 'var(--orange-text)', soft: 'var(--orange-soft)', on: 'var(--on-orange)' },
        ink:     { DEFAULT: 'var(--text-primary)', heading: 'var(--text-heading)', muted: 'var(--text-muted)', faint: 'var(--text-faint)' },
        line:    { DEFAULT: 'var(--border)', strong: 'var(--border-strong)' },
        success: 'var(--success)', warning: 'var(--warning)', danger: 'var(--danger)', info: 'var(--info)',
      },
    },
  },
};
```

---

## 2a. Live updates

`assets/js/live.js` polls `admin/live.php` every 20 seconds, only while the tab is visible, and updates the page without a reload.

| What updates | How to hook it up |
|---|---|
| Any number | `data-live-count="pendingResidents"` (keys: `pendingResidents`, `pendingCerts`, `openAid`, `residents`, `households`, `newThisMonth`) |
| Sidebar badges, top-bar bell | Automatic |
| "Needs attention" cards | `data-live-task="<key>"` plus `data-label-waiting/clear`, `data-cta-waiting/clear`, `data-icon` |
| Activity feed | `data-live-list="activity"` and `data-top-id="<newest audit id>"` (audit.view roles only) |
| Relative times | `<time data-live-ago datetime="ISO">` |

Rules:
- **Changed numbers glow briefly** and count up; this animation is skipped for reduced-motion users.
- **New work shows a toast** in the bottom right with a single action button, announced politely to screen readers. It stays while hovered or focused and closes on its own after 12 seconds.
- **The top-bar "Live" pill** shows the state in words: Live · 8s ago / Paused (tab in the background) / Offline (retrying every 60 seconds) / Signed out.
- **Polling never keeps a session alive.** `live.php` refuses requests after the 20-minute inactivity timeout and never resets the timer, so an unattended open tab still signs out.
- **Only permitted data is returned.** `live.php` checks each count against the role's permissions, the same as the pages do.

---

## 3. Typography

Font: **Inter**, self-hosted (works offline on the LAN). Base size is **15px**.

| Token | Size | Use |
|---|---|---|
| `--fs-2xl` | 32px | Key numbers, hero greeting |
| `--fs-xl` | 26px | Page titles (`.page-title`), weight 700 |
| `--fs-lg` | 20px | Section titles, weight 650 |
| `--fs-md` | 17px | Card titles (`.card-header`), weight 650 |
| `--fs-base` | 15px | Body, inputs, buttons, sidebar links |
| `--fs-sm` | 14px | Labels, table headers, secondary text |
| `--fs-xs` | 13px | Badges, captions: **the minimum. Nothing smaller.** |

Rules:
- **Sentence case everywhere** ("Pending registrations", not "PENDING REGISTRATIONS"). The only all-caps text is the small sidebar group labels.
- Numbers in tables and stat cards use `.tabular` so digits line up.
- Write labels in plain language: "Add a resident", not "Create Entity".

---

## 4. Spacing and layout

8px grid: `--space-2` 8 · `--space-4` 16 · `--space-5` 24 · `--space-6` 32 · `--space-8` 48.

| Where | Value |
|---|---|
| Page padding | 32px (16px on phones) |
| Between cards and form fields | 16px everywhere. `g-3` and `g-4` rows both resolve to a 16px gutter, and the dashboard grids use the same 16px, so side-by-side items always have identical gaps |
| Inside cards | 24px; card header 18px × 24px |
| Between form fields | 16px both ways (`.form-grid`, two equal columns) |
| Table cells | 14px × 18px |

- Content width caps at 1480px; the dashboard at 1360px.
- Forms fill their card; use `.form-grid` for equal columns (two by default, one on phones). Add `class="full"` for a field that spans the row.

---

## 5. Components

### Buttons

| Class | Height | Use |
|---|---|---|
| `.btn-primary` | 42px | The single main action on a screen |
| `.btn-outline-secondary` | 42px | Secondary actions (Cancel, Export, Back) |
| `.btn-success` / `.btn-danger` | 42px | Approve / Reject, Delete (always confirm first) |
| `.btn-sm` | 36px | Inside toolbars and card headers |
| `.btn-lg` | 52px | Hero and sign-in actions |
| `.btn-icon` | 38px | Row actions in tables. **Must have `title` and `aria-label`.** |

Every button has a visible text label, except `.btn-icon` in dense tables, which needs a tooltip and an aria-label.

### Forms

- Inputs are 44px tall with a 3:1 border, so fields are visible to low-vision users.
- Every input has a visible `<label class="form-label">`. Placeholders are examples, never the label.
- Help text goes in `.form-text` under the field; errors use `.is-invalid` plus `.invalid-feedback`, with words, not just red.
- Mark required fields with `*` and say so in the form's intro if there are many.

### Cards

`.card` → `.card-header` (title + optional `.card-subtitle`) → `.card-body`.
One topic per card. Put at most one action in the header (top right, `.btn-sm`).

### Tables

- Sentence-case headers, 14px; cells 14.4px with 14px × 18px padding.
- Name or title column first and in `fw-600`; numbers right-aligned with `.tabular`.
- Row actions on the right as `.btn-icon` (with labels), or labeled buttons when there are only one or two.
- Empty tables show `.empty-state` with an icon, a title, and what to do next.

### Badges and status

Use `.badge-status-{active|pending|approved|rejected|published|draft|archived|…}`. Each one has a colored dot **and** a word. Never invent a color for a status; map it to one of the five status families above.

### Alerts and messages

`.alert-success|warning|danger|info`: tinted background, 4px colored left edge, 15px text. Write the message as a full sentence that says what happened and what to do next.

### Navigation

- On desktop the sidebar and top bar float: inset 12px from the window edge, 20px / 18px corners, a hairline on every side. The sidebar stays fixed; only the content area changes on navigation.
- The sidebar is navy. Sidebar links are 44px tall. The active page gets an orange-tinted wash, an orange left marker with a soft glow, a white label and an orange icon. Count badges are orange with navy text.
- Tabs (`.nav-tabs`) are pills: a rounded track with 44px-tall pill buttons. The active pill fills light navy with navy text, a navy edge and a soft orange glow; the switch animates in 0.22s (off under reduced motion). Use them instead of stacking sections on top of each other (e.g. GIS → Emergency planning / By purok).
- In-page tabs that are links (Certificates status, Benefits sections) carry `data-spa`, so switching swaps only the content area like the sidebar does. Tabs that toggle panels use `role="tab"` / `role="tabpanel"` with arrow-key support (see `admin/gis.php`).

---

## 6. Accessibility checklist (every new screen)

- [ ] Text contrast: body ≥ 7:1, everything readable ≥ 4.5:1 (use the text tokens and you get this for free).
- [ ] Every clickable thing is ≥ 44px tall (36px for `.btn-sm` inside toolbars).
- [ ] Every icon-only control has `title` and `aria-label`.
- [ ] Keyboard: Tab reaches everything in a sensible order, and the focus ring is visible (do not remove `:focus-visible` styles).
- [ ] Nothing relies on color alone (statuses have words, trends say "Up 12%", errors say what is wrong).
- [ ] Charts have a text summary or a list of the numbers.
- [ ] Works at 200% browser zoom and at 375px phone width without sideways scrolling.
- [ ] Respects `prefers-reduced-motion` (the base styles already turn off animation).

---

## 7. Do and don't

| Do | Don't |
|---|---|
| Use a token: `color: var(--text-muted)` | Hard-code a hex (breaks the next rebrand) |
| One navy primary button per screen | Three navy buttons competing |
| "Approve" and "Reject" as labeled buttons | ✓ and ✗ icons with no text |
| Sentence case labels | Tiny ALL-CAPS labels |
| Dark slate text on orange fills; `--orange-text` for orange words | White text on orange (2.8:1) or orange text on canvas (2.6:1) |
| Status as dot + word | Status as a colored dot only |
| 13px minimum text | 11–12px "fine print" |

---

## 8. Versioning

When you change a stylesheet, bump its `?v=` number where it is linked
(`admin/includes/sidebar.php` for admin, each public page for `public.css`, and the `@import` in both for `theme.css`)
so browsers load the new file instead of a cached copy.

---

## Public portal

The public pages (index, register, request-certificate, track-request, verify, login, forgot-password, setup) use
`<html data-theme="portal" data-bs-theme="light">` and the same navy and orange palette as the admin panel.
`html[data-theme="portal"]` in `theme.css` only swaps the font (Inter + JetBrains Mono) and tighter corners; the
portal rules at the end of `public.css` still read a few legacy names (`--gray-*`, `--green-*`), which now map to the
cool neutrals and navy. Navy is the primary button and link color; service links and "Forgot password?" use
`--accent-bright` (orange text, `#C2410C`). The offline verifier (`verify.php` inline styles) uses the same hexes.

The nav marks the current page with a frosted pill that slides to whichever link you hover.

Shared pieces: `includes/portal-header.php` (government strip with flag marker, glass sticky nav with a sliding
active-route indicator, staff profile dropdown) and `includes/portal-footer.php` (privacy note citing RA 10173,
`DocuNest v{APP_VERSION}`, Bootstrap + `assets/js/portal.js`).

`portal.js` adds: Ctrl/⌘+K to focus `[data-portal-search]`; live announcement search + category chips; hero counters
that count up and refresh every 30 s from `api/portal-stats.php` (aggregate counts only, no personal data);
a loading shimmer on submitted forms and primary links, which blocks double submits without disabling the button
(so its name/value is still sent).

Status pills (`.badge-status-*`) carry a dot; pending ones pulse. Cards and hero counters lift 2px with a colored
shadow on hover; buttons scale to 98% when pressed. All motion stops under `prefers-reduced-motion`.
