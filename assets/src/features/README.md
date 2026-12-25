# Helix feature UI guide

Every feature lives in its own folder `assets/src/features/<id>/` and is
discovered automatically. Folders whose name starts with `_` (such as
`_example/`) are ignored. Copy `_example/` to start.

```
features/<id>/
  index.js     manifest (default export), loaded eagerly: keep it tiny
  Page.js      route component(s), loaded lazily
  Card.js      dashboard card(s), loaded lazily
  style.scss   feature styles, scoped under .hlx-f-<id>
```

## Manifest (`index.js`)

```js
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss'; // import styles here (eager) so they ship in index.css

export default {
	id: 'vulns',                        // = backend feature id
	title: __( 'Vulnerabilities', 'helix' ),
	icon: 'shield',                     // name from components/Icon.js
	tier: 'core',                       // 'core' | 'early-access'
	routes: [ { path: '/vulns', title: __( 'Vulnerabilities', 'helix' ), component: lazy( () => import( './Page' ) ) },
	          { path: '/vulns/:slug', title: …, component: lazy( () => import( './Detail' ) ) } ],
	nav: [ { path: '/vulns', label: __( 'Vulnerabilities', 'helix' ), group: 'protect', order: 20 } ],
	dashboard: [ { id: 'vulns', order: 30, span: 1, component: lazy( () => import( './Card' ) ) } ],
	commands: [ { id: 'scan-vulns', label: __( 'Check for vulnerabilities', 'helix' ), keywords: [ 'cve' ], run: ( shell ) => … } ],
	settings: { component: lazy( () => import( './Settings' ) ), order: 40 },
	issueActions: [ { id: 'ignore-cve', label: …, icon: 'eye-off', when: ( issue ) => issue.type === 'vuln', run: ( issue, shell ) => … } ],
	globalPanels: [ { id: 'assistant', component: lazy( () => import( './Panel' ) ) } ],
};
```

- `nav.group`: `overview | monitor | improve | protect | agency | system`.
- Routes get props `{ params, routeParams }`: `params` = URL query (minus
  `page`/`p`), `routeParams` = `:segments`. Paths that equal a core page key
  (`/issues`, `/scan`, `/` = dashboard, …) keep the WordPress submenu URL;
  other paths live at `admin.php?page=helix&p=/your/path`.
- A feature disabled in `helixData.features[id].enabled === false` is skipped.
- Each route renders inside an error boundary + `<Suspense>` with a skeleton,
  so a crashing feature never takes down the shell. Unknown paths show a 404.
- Dashboard: `span` is 1, 2 or 3 columns of the overview grid. Cards render
  their own `<Card>`.
- Global panels are mounted once beside the app (e.g. an assistant drawer that
  listens for `helix:open-assistant`).

## Shell API

```js
import { useShell } from '../../app/shell';
const shell = useShell();
shell.navigate( '/vulns', { severity: 'high' } );      // or a core key: 'issues'
shell.toast.success( 'Saved' );                        // show/success/error/info/warning
shell.undoToast( 'Issue ignored', () => restore() );   // toast with Undo action
if ( await shell.confirm( { title, message, confirmLabel, danger: true } ) ) { … }
shell.openDrawer( { title, subtitle, content: <X/>, footer, width: 560 } ); shell.closeDrawer();
shell.openAssistant( { issueId } );                    // fires 'helix:open-assistant'
shell.setPageTitle( 'Vulnerabilities' );
shell.bus.on( 'scan:finished', fn ); shell.bus.emit( 'x', detail ); // also window 'helix:x'
```

Events used by the shell: `palette:open`, `shortcuts:open`, `tour:start`,
`open-assistant`, `refresh:/rating`, `refresh:/notifications`
(emit `bus.emit( 'refresh:/rating' )` after a scan to update the grade chip).

## API helper

```js
import { request, api, useApi, errorMessage, isMissingRoute } from '../../app';
request( '/vulns', { query: { page: 2 } } );                // GET helix/v1/vulns
request( '/vulns/scan', { method: 'POST', data: {} } );
const { data, error, loading, refetch } = useApi( () => request( '/vulns' ), [ dep ] );
```

## Styling rules

- Scope under `.hlx-root .hlx-f-<id>`; use tokens only (`var(--hlx-…)`), no
  raw colours. Spacing on the 4px grid (`--hlx-space-1…12`), radii
  `--hlx-radius-sm|md|lg` (6/8/12).
- Colour: neutrals `--hlx-bg|surface|surface-2|surface-3|border|border-strong|text|text-2|muted|faint`,
  accent `--hlx-accent|accent-strong|accent-text|accent-soft`, tones
  `--hlx-{success|warning|orange|danger|info|neutral|brand}-{fg|bg|solid}`,
  severity `--hlx-sev-{critical|high|medium|low|info}`.
- No gradients, glows, emoji, or sparkle icons. Hairlines instead of shadows;
  elevation only for overlays. Sentence case. `tabular-nums` on numbers.
- Motion 120–240ms (`--hlx-dur-fast|dur|dur-slow`, `--hlx-ease`), and always
  off under `prefers-reduced-motion`.

## Components (import from `../../components`)

| Component | Props |
| --- | --- |
| `Button` | `variant` primary\|secondary\|ghost\|danger, `size` sm\|md\|lg, `icon`, `iconRight`, `loading`, `disabled`, `block`, `href` \| `to`+`params` (in-app link), `onClick` |
| `IconButton` | `icon`, `label` (required, used as aria-label + title), `size`, `variant` |
| `Link` | `to`, `params`, `href`, `children` |
| `Icon` | `name`, `size` (16/20), `title` (makes it non-decorative), `strokeWidth`. `ICON_NAMES` lists all |
| `Badge` | `tone`, `icon`, `size` sm\|md |
| `SeverityBadge` | `severity` critical\|high\|medium\|low\|info, `size` |
| `StatusBadge` | `status`, `type` |
| `Tag` | `tone`, `icon`, `dot`, `onRemove`, `removeLabel` |
| `EarlyAccessTag` | – |
| `GradeChip` | `grade` A+…F, `score`, `size` sm\|md\|lg, `label` |
| `Card` / `CardHeader` | Card: `pad`, `className`; CardHeader: `title`, `subtitle`, `icon`, `actions`, `level` |
| `StatCard` | `label`, `value`, `suffix`, `icon`, `tone`, `hint`, `trend`, `to`, `params`, `onClick`, `loading` |
| `DataTable` | `columns` [{ key, label, sortable, numeric, align, width, render(row), sortValue(row), primary, hideLabel }], `rows`, `rowKey`, `caption`, `sort`+`onSort` (server) or `defaultSort` (client), `selectable`, `selected`, `onSelect(keys)`, `onRowClick(row)`, `rowLabel(row)`, `loading`, `skeletonRows`, `empty` (node), `perPage` (client paging) or `page`+`perPage`+`total`+`onPage` (server), `maxHeight` (sticky header scroll), `density` default\|compact |
| `Table` | legacy table: `columns`, `rows`, `sort`, `onSort`, `onRowClick`, `loading` |
| `FilterBar` | `filters` [{ key, label, multiple, options:[{ value, label, count }] }], `values`, `onChange(partial)`, `onClear`, `search`, `searchKey`, `searchPlaceholder`, `actions`, `resultCount` |
| `useUrlFilters(keys, { search: 'q' })` | returns `[ values, setValues(partial), clear() ]`, synced to the URL |
| `Tabs` | `tabs` [{ id, label, icon, count, content }], `selected`, `onSelect`, `initial`, `label` |
| `SegmentedControl` | `options` [{ value, label, icon }], `value`, `onChange`, `label`, `size` sm\|md |
| `Drawer` | `open`, `onClose`, `title`, `subtitle`, `header`, `footer`, `width` |
| `Modal` | `open`, `onClose`, `title`, `description`, `footer`, `size` sm\|md\|lg, `role` |
| `ConfirmDialog` | `open`, `title`, `message`, `confirmLabel`, `cancelLabel`, `danger`, `busy`, `onConfirm`, `onCancel` (prefer `shell.confirm()`) |
| `Popover` | `open`, `onClose`, `anchorRef`, `placement` bottom-start\|bottom-end, `label`, `role`, `width` |
| `Menu` | `trigger` (element), `items` [{ id, label, icon, onSelect, danger, disabled, shortcut } \| { separator: true }], `label`, `placement` |
| `Tooltip` | `content`, `placement`, children = trigger |
| `useToast()` | `{ show(msg, { type, title, action:{label,onClick}, timeout }), success, error, info, warning, dismiss }` |
| `Input` | `label`, `value`, `onChange(value)`, `type`, `help`, `error`, `hideLabel`, `prefix`, `suffix`, `required` |
| `Textarea` | `label`, `value`, `onChange(value)`, `rows`, `help`, `error`, `mono` |
| `Select` | `label`, `value`, `onChange`, `options` [{ value, label }], `hideLabel` |
| `Checkbox` | `label`, `checked`, `indeterminate`, `onChange(bool)`, `disabled`, `hideLabel`, `help` |
| `Switch` / `Toggle` | `label`, `checked`, `onChange(bool)`, `help`, `disabled`, `hideLabel` |
| `SearchField` / `SearchInput` | `value`, `onChange(value)` (debounced), `onSubmit`, `label`, `placeholder`, `debounce` |
| `TextField` | legacy input: `label`, `value`, `onChange`, `type`, `multiline`, `rows`, `help` |
| `Skeleton` | `width`, `height`, `radius`, `circle`, `lines`; `SkeletonCard` `lines`; `RouteSkeleton` |
| `EmptyState` | `title`, `description`, `illustration`, `action`, `secondary`, `compact` (always give a next action) |
| `ErrorState` | `error`, `onRetry` |
| `ProgressBar` | `value`, `max`, `tone`, `label` |
| `ScoreRing` | `score` 0–100, `size`, `stroke`, `label`, `sublabel`, `tone` |
| `HealthRing` | animated legacy ring: `score`, `status`, `size` |
| `Sparkline` | `data` (numbers), `width`, `height`, `tone`, `label` |
| `TrendChart` | `series`, `labels`, `height`, `label` (has data-table toggle) |
| `BarList` | `items` [{ label, value, tone }], `max` |
| `StackedBar` | `segments` [{ key, label, value, tone }], `label`, `showLegend`, `height` |
| `Kbd` | `keys` 'mod+k' \| ['g','i'] \| 'esc' |
| `CodeBlock` | `code`, `language`, `label`, `maxHeight` (copy built in) |
| `CopyButton` | `text` (string or fn), `label`, `copiedLabel`, `showLabel`, `size` |
| `RelativeTime` | `date`, `fallback` (exact time in tooltip) |
| `Callout` | `tone` info\|success\|warning\|danger\|neutral, `title`, `icon`, `action` |
| `PageHeader` | `title`, `description`, `icon`, `actions`, `eyebrow`, `back`, `badge` |
| `Section` | `title`, `description`, `actions`, children |
| `KeyValue` | `items` / `data` |
| `Stack` | `direction`, `gap` (×4px), `align`, `justify`, `wrap`, `as` |
| `Grid` | `columns` (number or template), `min` (auto-fill min width), `gap` (×4px) |
| `Avatar` | `name`, `src`, `size` |
| `Reveal`, `CountUp`, `PageTransition` | motion primitives, reduced-motion safe |

Hooks: `useReducedMotion`, `useFocusTrap(ref, active, onEscape)`, `useId(prefix)`,
`useInView`, `usePresence(open, ms)`, `focusableIn(node)`.

## Accessibility checklist

Keyboard for everything (Tab, arrows in menus/tabs/segmented, Esc closes),
visible focus (never remove `:focus-visible`), labelled icon buttons, a
`caption` on every table, charts with a text/data-table alternative, colour
never the only signal (severity = icon + text + colour), AA contrast in light
and dark.
