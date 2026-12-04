# GX Glass: System UI Specification

A minimalist glassmorphism system for dashboards and admin tools: a cool mist canvas, frosted white panels, 1px gradient edges and layered navy-tinted shadows. **Navy** carries primary actions; an **orange** glow is reserved for **active** states.

| File | Holds |
|---|---|
| `assets/css/gx-glass.css` | Tokens, base, glass primitive, shell, every component, utilities, fallbacks |
| `assets/js/gx-glass.js` | Behavior: sidebar, menus, modals, toasts, tabs, table, command palette (`window.GX`) |
| `docs/gx-showcase.html` | Live reference: the full shell, a bento dashboard, a data table, modals, toasts, every control |

Everything uses the `gx-` prefix and is opted into with `<body class="gx">`, so it can sit beside Bootstrap and the DocuNest theme (`docs/DESIGN-SYSTEM.md`), which uses the same navy and orange palette, without collisions. No build step and no dependencies. Inter, JetBrains Mono and Font Awesome are already vendored in `assets/vendor/`.

---

## 1. Principles

1. **Navy acts, orange glows.** Navy fills the primary button and checked controls. Orange marks what is active (the current page rail, the selected tab, the selected row, the featured tile) and nothing else. A panel at rest gets a quiet edge.
2. **Glass needs light behind it.** The canvas carries faint orange and navy light pools and a masked grid (`.gx::before/::after`). Without them, frosted white reads as flat white.
3. **Contrast is computed, not eyeballed.** Text tokens are measured against a glass panel; chart colors are validated separately from UI accents (see §2.4).
4. **Never color alone.** Status = dot + word. Trend = arrow + signed value + period. Errors = icon + sentence.
5. **Degrade honestly.** No blur support, *Reduce transparency*, *Reduce motion*, Windows High Contrast and print each get a deliberate fallback (§9).

---

## 2. Tokens

All tokens live on `:root` in `gx-glass.css` §1. Change values there; never hard-code them in components.

### 2.0 Brand palette

| Name | Hex | Used as-is for | Text-safe step (when the hex can't carry text) |
|---|---|---|---|
| Navy Blue | `#1E3A8A` | Primary buttons, checked controls, links, info | n/a: white on navy is 10.4:1 |
| Orange | `#F97316` | Active rail, tab underline, selected row, glows, meters | `#C2410C` for orange text (5.2:1). Text **on** orange is `#1E293B` (5.2:1), never white (2.8:1) |
| Canvas (replaces Light Background `#FEF3E6`) | `#F3F6FB` cool mist | Canvas, under faint orange/navy light and a navy dot grid | n/a |
| Card White | `#FFFFFF` | Panels, inputs, dialogs | n/a |
| Text | `#334155` | Body text | n/a: 9.6:1 on canvas |
| Secondary | `#64748B` | Placeholders on white, icons, neutral dots | `#56657A` for secondary text on canvas (5.4:1); `#64748B` is 4.4:1 there |
| Success | `#16A34A` | Dots, icons, fills | `#166534` for success text on its tint (6.5:1) |
| Danger | `#DC2626` | Dots, fills, destructive buttons (white text 4.8:1) | `#B91C1C` for danger text on its tint (5.3:1) |

### 2.1 Surfaces

| Token | Value | Use |
|---|---|---|
| `--gx-bg` | `#F3F6FB` | Canvas (plus orange/navy light pools and a fading navy dot grid in `.gx::before/::after`) |
| `--gx-bg-elev` / `-2` | `#FFFFFF` / `#F8FAFD` | Opaque fallback for glass; modal footer band |
| `--gx-bg-well` | `rgba(255,255,255,.85)` | Recessed: inputs, tracks, `.gx-well` |
| `--gx-glass-1` | `rgba(255,255,255,.62)` | Cards, bento tiles |
| `--gx-glass-2` | `rgba(255,255,255,.74)` | Sidebar, top bar |
| `--gx-glass-3` | `rgba(255,255,255,.92)` | Modals, menus, toasts (content must stay readable over anything) |
| `--gx-glass-tint` | white 65% → 0 vertical gradient | Sheen layered over every glass fill |
| `--gx-blur-sm` / `--gx-blur` / `--gx-blur-lg` | 12 / 16 / 20px | Subtle / default / overlays |

### 2.2 Edges, lines and elevation

| Token | Use |
|---|---|
| `--gx-edge` | Default 1px gradient edge: white highlight top-left → faint navy → orange hint bottom-right |
| `--gx-edge-glow` | Active/featured edge (orange → navy) |
| `--gx-edge-soft` | Neutral edge, white → faint navy |
| `--gx-line` / `--gx-line-strong` | Dividers inside panels / table header rule, secondary button edge |
| `--gx-line-field` `#7C8799` | Form-control borders: 3.6:1 on white, 3.3:1 on canvas (WCAG 1.4.11) |
| `--gx-shadow-1/2/3` | 2-, 3- and 4-layer navy-tinted shadows: contact, ambient, long throw (1 = controls, 2 = panels, 3 = overlays) |
| `--gx-inset` | 1px white top highlight, added to every glass shadow |
| `--gx-glow-orange` / `--gx-glow-navy` | 3-layer glow: 1px ring + near glow + far glow |
| `--gx-focus` | Focus ring: 2px white gap + 2px navy + soft orange halo (navy carries the 3:1; orange alone is 2.8:1 on white) |

### 2.3 Color and text

| Token | Value | Contrast | Use |
|---|---|---|---|
| `--gx-text-1` | `#1E293B` | 13.5:1 on canvas | Headings, values, active labels |
| `--gx-text-2` | `#334155` | 9.6:1 on canvas | Body |
| `--gx-text-3` | `#56657A` | 5.5:1 on canvas | Secondary text, table headers, axis labels |
| `--gx-text-4` | `#64748B` | 4.8:1 on white | Placeholders, timestamps, captions on white only |
| `--gx-navy` / `-500` / `-800` | `#1E3A8A` / `#2D4FB3` / `#172F72` | 10.4:1 (white text) | Primary fills, links, checked controls |
| `--gx-orange` / `-600` / `-700` | `#F97316` / `#EA580C` / `#C2410C` | 5.2:1 (700 on white) | Glows and markers (base), orange text and icons (700) |
| `--gx-accent-grad` | navy-500 → navy | | Primary button, checked controls, brand mark |
| `--gx-orange-grad` | orange-400 → 600 | | Orange fills when a gradient is wanted |
| `--gx-on-accent` / `--gx-on-orange` | `#FFFFFF` / `#1E293B` | 10.4:1 / 5.2:1 | Text on navy fills / text on orange fills |

Status families (`--gx-{success|warning|danger|info|neutral}` with `-text`, `-bg` and `-line`): the base hue is for dots and fills, `-text` for words. Success `#16A34A`/`#166534`, warning `#D97706`/`#92400E`, danger `#DC2626`/`#B91C1C`, info `#1E3A8A`, neutral `#64748B`/`#334155`. These are reserved for state and are never reused as a chart series.

### 2.4 Chart marks

Brand navy is too dark for chart marks (it falls outside the light-mode lightness band), so charts use a validated set built from the palette. Assign in this order, never cycled:

| Slot | Token | Hex |
|---|---|---|
| 1 | `--gx-chart-1` | `#2F52B8` navy |
| 2 | `--gx-chart-2` | `#E06410` orange |
| 3 | `--gx-chart-3` | `#0B8C80` teal |
| 4 | `--gx-chart-4` | `#8155E0` violet |
| 5 | `--gx-chart-5` | `#C8478F` pink |
| 6 | `--gx-chart-6` | `#A07A12` ochre |

Validated against `#FFFFFF`: OKLCH L 0.43–0.77 ✓, chroma ≥ 0.1 ✓, worst adjacent CVD ΔE 12.0 ✓, normal-vision ΔE 18.1 ✓, all ≥ 3:1 ✓. Mark rules: 2px lines, ~10% area wash, bars ≤ 24px thick with a 4px rounded end, end dots r ≥ 4 with a 2px white ring (`--gx-chart-surface`), 1px solid recessive gridlines, one y-axis only. Labels and values use text tokens, never the series color. Two or more series get a legend; every chart gets a hover tooltip and a `role="img"` + `aria-label` summary.

### 2.5 Type, space, radius and motion

| | Tokens |
|---|---|
| Fonts | `--gx-font` Inter · `--gx-mono` JetBrains Mono (IDs, hashes, regions, timestamps, code) |
| Sizes | `xs` 12 · `sm` 13 · `base` 14 · `md` 16 · `lg` 18 · `xl` 24 · `2xl` 32 · `3xl` 48 (hero figure, one per view) |
| Space | 4px base: `--gx-1` 4 · `2` 8 · `3` 12 · `4` 16 · `5` 20 · `6` 24 · `8` 32 · `10` 40 · `12` 48 · `16` 64 |
| Radius | `xs` 6 · `sm` 8 · `md` 10 (controls) · `lg` 14 (menus, toasts) · `xl` 18 (cards, top bar) · `2xl` 24 (sidebar, modals) · `full` |
| Motion | `--gx-ease` (standard) · `--gx-ease-out` (enter) · 120 / 200 / 320ms |
| Layers | top bar 30 · sidebar 40 · menu 50 · scrim 60 · drawer 70 · tooltip 80 · toast 90 (toasts also enter the top layer, §8) |

Headings use weight 600 and −0.015em tracking. Large standalone numbers keep proportional figures; table columns use `.gx-tabular`.

---

## 3. The glass primitive

Every glass surface is three layers:

```
┌ ::before  1px gradient ring (masked, pointer-events: none, z 2)
├ element   tint gradient + rgba fill + backdrop blur(16px) saturate(160%)
└ shadow    layered drop shadow + 1px inset top highlight
```

The edge is a masked `::before` (`mask-composite: exclude`) because `border-image` can't follow a border radius. Components set custom properties instead of re-declaring the recipe:

| Property | Default | Override to… |
|---|---|---|
| `--gx-glass-fill` | `--gx-glass-1` | change opacity (sidebar uses `-2`, overlays `-3`) |
| `--gx-glass-blur` | `--gx-blur` | soften or strengthen |
| `--gx-glass-shadow` | `--gx-shadow-2` | change elevation |
| `--gx-edge-current` | `--gx-edge` | `--gx-edge-glow` for active, any gradient for toned edges |

**Caveat:** `backdrop-filter` makes an element the containing block for `position: fixed` descendants. Keep fixed UI (modals, toasts, scrims) at body level. Dialogs and the toaster use the top layer, so they are unaffected.

---

## 4. App shell

```
desktop ≥1024                                   tablet/phone <1024
┌─12─┬──────────────────────────────────┐       ┌──────────────────────────┐
│    │ ☰  crumbs …   [⌕ Search  Ctrl K] ● 🔔 ◉ │  │ ☰ crumb      ⌕  🔔  ◉    │ sticky top bar
│ S  ├──────────────────────────────────┤       ├──────────────────────────┤
│ I  │ eyebrow                           │       │ page header (wraps)      │
│ D  │ Page title               [actions]│       │ tiles stack 1-up         │
│ E  │ ┌────┬────┬────┬────┐             │       │ …                        │
│ B  │ │kpi │kpi │kpi │kpi │  bento 12   │       └──────────────────────────┘
│ A  │ ├────┴────┴────┼────┤             │        sidebar → off-canvas drawer
│ R  │ │ chart (8×2)  │ 4×2│             │        with blurred scrim
│    │ ├────┬────┬────┼────┤             │
│    │ │ 4  │ 4  │ 4  │                  │
│    │ ├────┴────┴────┴────┤             │
│    │ │ table (12)        │             │
└────┴──────────────────────────────────┘
```

| Part | Spec |
|---|---|
| `.gx-app` | Grid `[sidebar] [minmax(0,1fr)]`; animates `grid-template-columns` 320ms. State lives in `data-sidebar="expanded \| collapsed \| open"` |
| `.gx-sidebar` | Floating: inset 12px, radius 24, sticky, full height, `--gx-glass-2`. Head 60px (brand), scrolling body (nav), foot (usage meter + user) |
| Rail (collapsed) | 76px wide. Labels, badges and kbd hints hide; group labels become hairlines; `data-gx-tip` tooltips appear on the right. Remembered per browser (`localStorage gx.sidebar`) |
| Drawer (<1024) | Fixed, slides in 320ms, `--gx-glass-3`, scrim with 4px blur. Esc, scrim click or following a link closes it; focus moves in and returns to the toggle |
| `.gx-nav-link` | 40px tall, radius 10. Hover: 7% slate wash. Active (`aria-current="page"`): orange→transparent wash, inset orange hairline, orange icon with a soft glow, and a 3px orange→navy **rail** at the panel edge |
| `.gx-topbar` | Sticky at 12px, 60px tall, radius 18, `--gx-glass-2`, shadow-1. Toggle · breadcrumb · spacer · search trigger · status pill · icon buttons · avatar menu |
| `.gx-search-trigger` | Looks like a field, opens the command palette; collapses to a 38px icon below 1024 |
| `.gx-page` | Max 1440px, centered; padding 32/16 → 24/8 below 1024 |
| `.gx-page-header` | Eyebrow (orange-700, caps) · title 24/600 · subtitle text-3 · actions right-aligned, wrapping |

Breakpoints: **640** (phone: sheet modals, toasts full width, breadcrumb trimmed) · **768** (bento 1-up) · **1024** (drawer vs rail) · **1280** (bento 12 → 6). Verified at 375px with no horizontal page scroll.

---

## 5. Bento analytics grid

`.gx-bento` is 12 columns with 16px gaps, `minmax(132px, auto)` rows and `grid-auto-flow: dense`. Tiles are `.gx-tile` plus span classes:

| Class | ≥1280 (12 col) | 768–1279 (6 col) | <768 |
|---|---|---|---|
| `.gx-span-3` | ¼ | ½ | full |
| `.gx-span-4`, `-5` | ⅓ | ½ | full |
| `.gx-span-6` … `-12` | as named | full | full |
| `.gx-rows-2`, `-3` | tall | tall | auto |

Tile content patterns:

| Pattern | Anatomy | Rules |
|---|---|---|
| **KPI** | `.gx-tile-head` (`.gx-icon-chip` + label) → `.gx-kpi-value` (32/600, unit in `<small>`) → `.gx-kpi-foot` (`.gx-delta` + `.gx-kpi-spark`) | `.gx-delta[data-trend=good\|bad\|flat]`: color says whether the change is good, the arrow and sign say the direction ("↑ 0.04 pt" in red for errors). Sparkline is a gray line with an orange current point |
| **Featured** | Any tile + `.is-active` | Orange→navy glow edge + soft halo. Max one per view |
| **Chart** | Title + subtitle + `.gx-legend` → `.gx-chart` | See §2.4. Crosshair + tooltip on hover |
| **Meter** | `.gx-meter-row` (label, **value** / max) → `.gx-meter[data-level=ok\|warn\|crit]` | Track is a faint tint of the fill's own hue; `role="meter"` + aria values |
| **Feed** | `.gx-feed > .gx-feed-item` (toned dot, text, mono time) | Max 3–5 items per tile, with a "View all" link |

---

## 6. Advanced data table

```
.gx-table-card [data-gx-table data-page-size]
├ .gx-table-toolbar   title · search · filter chips · density · export
├ .gx-bulkbar         appears on selection: "3 rows selected" · actions · clear
├ .gx-table-scroll    the only horizontal scroller; optional --gx-table-max-h
│  └ table.gx-table   sticky blurred thead · rows · .gx-empty
└ .gx-table-footer    "Showing 1–6 of 12" (aria-live) · .gx-pagination
```

| Feature | Markup / behavior |
|---|---|
| Sort | `<th data-key data-type="number" aria-sort="none"><button class="gx-sort">`. Click cycles asc/desc; the active header darkens with an orange arrow; `aria-sort` updates |
| Sort values | `td[data-key][data-value]` (raw value), so "2m ago" sorts by minutes |
| Search | `input[data-gx-table-search]`, full-row text match, resets to page 1 |
| Filter chips | `button.gx-chip[data-gx-table-filter="status:degraded"][aria-pressed]`, single-select |
| Selection | Header `.gx-check` selects visible rows (indeterminate when partial). Selected rows: `aria-selected="true"`, orange wash + 2px orange inset rail |
| Density | `select[data-gx-density]` → `table[data-density=compact\|default\|comfortable]` (7 / 12 / 16px cell padding) |
| Cells | `.gx-cell-main` (icon chip + `.gx-cell-title` + mono `.gx-id`), `.gx-num` (right-aligned, tabular), `.gx-row-actions` (60% opacity, 100% on row hover or focus) |
| Empty | `[data-gx-table-empty]` holds a `.gx-empty` (icon, title, next step) |
| Loading | Rows of `.gx-skeleton`, or a `.gx-progress` under the toolbar |
| API | `card.gx.render()`, `card.gx.selected()` → selected `<tr>`s |

---

## 7. Interactive control modals

Native `<dialog class="gx-modal">` (top layer, focus trap, Esc). Sizes: `data-size="sm"` 420 · default 560 · `lg` 780 · `xl` 1040. Below 640px every modal becomes a bottom sheet.

```
.gx-modal-header   .gx-modal-icon · title (18/600) + desc · close (ghost icon)
.gx-modal-body     scrolls; 20px rhythm; .gx-form-grid (2 → 1 col), .gx-fieldset, .gx-well switch groups
.gx-modal-footer   help link (left) · Cancel (ghost) · primary action (right); light band + hairline
```

| Behavior | Detail |
|---|---|
| Open / close | `data-gx-open="id"`, `data-gx-close`, `GX.modal.open/close(id)`. Animates in (scale .97 → 1, 320ms) and out (200ms) |
| Dismiss | Esc and backdrop click both animate out; `data-gx-static` disables both for blocking flows |
| Focus | `[autofocus]`, otherwise the first field. The browser returns focus to the opener |
| Backdrop | 38% navy + 6px blur + faint orange center light |
| Busy | Submit sets `aria-busy="true"` on the primary button (spinner, width kept, double submit blocked) |
| Destructive | `data-tone="danger"` on the header tints the icon; the confirm button stays disabled until the user types the resource name (see `#modalDelete`) |

**Command palette** (`dialog.gx-cmd`): opened with Ctrl/⌘+K, `[data-gx-cmd-open]` or the top-bar trigger. Combobox input + listbox, grouped results, ↑/↓/Enter, `data-keywords` for synonyms, empty state, and a key-hint footer.

---

## 8. Floating toasts

```js
const dismiss = GX.toast({
  title: 'Deployment started',                 // required, a short outcome
  message: 'api-gateway → production.',        // optional, one sentence
  tone: 'success',                             // success | warning | danger | info | accent
  duration: 6000,                              // ms; 0 = stays until dismissed
  action: { label: 'View logs', onClick() {} } // optional, at most one
});
```

Declarative: `<button data-gx-toast='{"title":"…","tone":"info"}'>`.

| Spec | Detail |
|---|---|
| Position | Bottom-right, 16px inset, 380px wide, newest at the bottom; full width minus 8px on phones |
| Surface | `--gx-glass-3`, 20px blur, shadow-3, edge tinted by tone (`color-mix`) |
| Anatomy | Toned icon chip · title (14/600) · message (13, text-3) · optional action · close · 2px countdown bar |
| Timing | Pauses while hovered or focused (the timer and the bar both stop). At most 4 on screen; the oldest leaves first |
| Layering | The toaster is a `popover="manual"` and is re-raised on each toast, so toasts appear **above open modals** |
| A11y | `role="status"` + polite; danger uses `role="alert"` + assertive. Use `duration: 0` for errors the user must act on |

---

## 9. Controls reference

| Component | Class / markup | Sizes and states |
|---|---|---|
| Button | `.gx-btn` (secondary glass) + `-primary` (navy gradient, white text, navy glow) · `-ghost` · `-danger` | `-sm` 32 · default 40 · `-lg` 48 · `-icon` square · `-block`; `:disabled`, `aria-busy` |
| Input | `.gx-field > .gx-label + .gx-input + .gx-help \| .gx-error` | 40px well; focus: navy border + 3px orange ring + glow; `aria-invalid="true"` turns it red |
| Input group | `.gx-input-group > .gx-input-icon + .gx-input + .gx-input-addon` | Leading icon, trailing kbd/button |
| Select / textarea | `.gx-select`, `.gx-textarea` (`.gx-mono` for code) | Custom chevron; vertical resize |
| Checkbox / radio | `input.gx-check`, `input.gx-radio` inside `label.gx-choice` | 18px; checked = navy fill + white mark; indeterminate supported |
| Switch | `input[type=checkbox][role=switch].gx-switch`; rows in `.gx-switch-row` | 38×22; on = navy + soft orange glow |
| Segmented | `.gx-segmented[role=radiogroup] > label > input[type=radio] + span` | Selected = orange-tinted glass pill |
| Range | `input.gx-range` + `<output for>`; `data-prefix` / `data-suffix` | Gradient fill to the value, glowing thumb |
| Tabs | `[role=tablist].gx-tabs > .gx-tab[role=tab][aria-controls]` | Orange→navy underline; ←/→/Home/End |
| Chip | `button.gx-chip[aria-pressed]` | Dashed at rest; solid orange edge and tint when pressed |
| Menu | `[data-gx-menu=id]` + `.gx-menu#id[role=menu][hidden] > .gx-menu-item` | ↑/↓, Esc, click outside; `data-align="start"`; `data-tone="danger"` items |
| Tooltip | `data-gx-tip="Text"` (+ `data-gx-tip-pos=right\|bottom`) | 300ms delay; shows on hover and keyboard focus. Supplements `aria-label`, never replaces it |
| Badge | `.gx-badge[data-tone]` (+ `.gx-dotted`, `data-pulse`) | Always a word |
| Misc | `.gx-kbd`, `.gx-count`, `.gx-ping`, `.gx-avatar(-sm/-lg)`, `.gx-avatar-stack`, `.gx-status-pill`, `.gx-kv`, `.gx-progress`, `.gx-skeleton`, `.gx-empty` | |

---

## 10. Utility classes

| Group | Classes |
|---|---|
| Glass | `.gx-glass` · `.gx-glass-subtle` · `.gx-glass-strong` · `.gx-edge-glow` · `.gx-edge-soft` · `.gx-edge` (ring only) · `.gx-interactive` (lift + glow on hover) · `.gx-well` · `.gx-surface-solid` |
| Elevation | `.gx-shadow-1/2/3` · `.gx-glow-orange` · `.gx-glow-navy` |
| Lines | `.gx-hairline` · `-t` · `-b` · `.gx-divider` · `.gx-divider-glow` |
| Text | `.gx-text-1…4` · `.gx-text-accent/-success/-warning/-danger` · `.gx-text-gradient` · `.gx-text-glow` · `.gx-fs-xs…2xl` · `.gx-fw-400/500/600` · `.gx-mono` · `.gx-tabular` · `.gx-eyebrow` · `.gx-truncate` · `.gx-nowrap` |
| Layout | `.gx-stack` (column) · `.gx-row` · `.gx-cluster` (wrap) · `.gx-between` · `.gx-grid` (auto-fit, `--gx-min`) · `.gx-center` · `.gx-gap-1/2/3/4/6/8` (sets `--gx-gap`) · `.gx-grow` · `.gx-form-grid` + `.gx-full` |
| Spacing | `.gx-p-0/4/5/6` · `.gx-mt-2/4/6/8` · `.gx-mb-4/6` · `.gx-ml-auto` · `.gx-mt-auto` · `.gx-w-full` |
| Radius | `.gx-r-sm/md/lg/xl/2xl/full` |
| Visibility | `.gx-sr-only` · `.gx-hide-sm` (<640) · `.gx-sidebar-mobile-only` · `.gx-sidebar-desktop-only` |
| Motion | `.gx-fade-in` · `.gx-stagger` (children rise in 40ms apart) · `.gx-spin` |

Layout primitives read `--gx-gap` and `--gx-min`, so inline tuning stays token-based: `style="--gx-min:160px"`.

---

## 11. Accessibility and fallbacks

| Condition | Result |
|---|---|
| No `backdrop-filter` | Glass falls back to opaque `--gx-bg-elev` + tint |
| `prefers-reduced-transparency` | Opaque panels; ambient light and grid removed |
| `prefers-reduced-motion` | Animations and transitions about 0ms; no hover lift. The toast countdown keeps running because it carries information |
| `forced-colors` | Real `CanvasText` borders on panels and controls, gradient rings removed, `Highlight` for the current page and focus |
| Print | Shell chrome and toasts hidden; content flows |

Checklist for every screen: every icon-only button has an `aria-label` (and optionally `data-gx-tip`); the focus ring stays visible (don't override `--gx-focus`); statuses carry words; charts have `role="img"` with a summary; works at 375px and 200% zoom without page-level horizontal scroll; the only horizontal scroller is `.gx-table-scroll`.

---

## 12. Adopting it in DocuNest

The system is standalone; nothing in the current admin loads it yet. To pilot it on one page without touching the rest:

1. In the page's `<head>`, after Bootstrap, add `assets/vendor/inter/inter.css`, `assets/vendor/jetbrains-mono/jetbrains-mono.css` and `assets/css/gx-glass.css?v=1`. Before `</body>`, add `assets/js/gx-glass.js?v=1`.
2. Put `class="gx"` on `<body>` and build the page from `.gx-app` / `.gx-sidebar` / `.gx-main` (copy the markup from `docs/gx-showcase.html`).
3. Bootstrap's `.btn`, `.card` and `.table` are untouched, so old and new markup can coexist while you migrate.
4. Note the tension with DocuNest's own rules (`docs/DESIGN-SYSTEM.md`): GX uses a 14px base and 40px controls, tuned for developer density. DocuNest specifies 15px and 44px for older staff. For DocuNest, raise `--gx-fs-base` to `.9375rem` and `.gx-btn`'s `--gx-btn-h` to 44px.
5. Bump `?v=` on both files whenever you change them.
