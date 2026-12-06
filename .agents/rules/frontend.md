---
paths:
  - "resources/views/**"
  - "resources/js/**"
  - "resources/css/**"
---

# akop-pro — Frontend Guidelines

Moved out of `AGENTS.md` so it loads only when working on views, JS or CSS.
Safety-critical Blade traps (`@json` / `@disabled` on component tags, and
`type="button"` with `data-ak-ajax`) stay in `AGENTS.md`, which is always loaded.

## Design system (AKOP Pro · minimal, light theme)
- Minimalist light theme. Tokens live in `resources/css/app.css` (`@theme`): colors (`--color-*`), fonts, type scale (`--text-*`), spacing/metrics (`--spacing-*`), radii (`--radius-*`), custom animations.
- Fonts (Google): `--font-display` Hanken Grotesk (stand-in for Graphik, which isn't on Google Fonts — swap in a licensed Graphik `@font-face` when one is available), `--font-sans` Inter, `--font-mono` Space Mono.
- Palette: `canvas/surface/raised`, `ink/body/muted/faint/meta`, `line/line-2`, `accent(+press/soft/line)`, `good`, `bad`, `hot`.
- **The design scale (the design does NOT follow the 4px grid / Tailwind default scale — everything is tokenized in `@theme`):**
  - Typography (internal pages): `text-xs` = 12px, `text-sm` = 14px, `text-base` = 16px (= body), `text-lg` = 19px, `text-xl` = 21px, `text-2xl` = 25px. **Use these utilities** — do not write `text-[14px]`.
  - The header/top bar (`#app-header` in `components/layouts/layout.blade.php`) is **frozen** at the old scale (11/13/15) through the `text-hdr-xs` / `text-hdr-sm` / `text-hdr-base` tokens — use them there only, never on internal pages. Do not migrate the header to the regular `text-xs`/`text-sm`/`text-base`: that would resize it along with the rest of the app.
  - Radii: `rounded-field` (9px, inputs), `rounded-button` (10px, buttons), `rounded-card` (13px, cards), `rounded-lane` (4px, a board column and the cards on it — the agenda's week and the home's stages — and the "Para decidir hoje" card with its pile, after MeisterTask).
  - Metrics: `p-card`/`px-card` (22px, card padding), `h-control`/`w-control` (38px, button/icon-button), `size-icon-xs` (13px), `size-icon` (15px, default icon), `size-icon-lg` (18px, header icons).
  - Only use an arbitrary `[Npx]` for a genuinely unique structural metric (header row height, popover width, shell `max-w`, absolute positioning offsets) — never for the values above, which have tokens.
- Icons: **Heroicons** (`<x-heroicon-o-*>` / `<x-dynamic-component :component="'heroicon-o-'.$name" />`).
- `x-forms.*` components: input (icon/prefix/state/trailing), textarea, select, smart-select (single + `multiple`, with search/chips/keyboard), button (variant primary|ghost|icon|menu|link|danger — `link` is an action that reads as a link inside a sentence, "Copiar link"; `href` renders it as a link, `for` as a label that opens a file input), dropdown + dropdown-item (a button that opens a native-`popover` menu of link / file-label / AJAX-action rows; placement, and closing when a row is picked, live in `header.js`), label, hint, field, checkbox, radio, radio-group, switch, segmented, tag-toggle, file (dropzone), avatar (circular preview + upload), stepper, input-group, swatch (a colour chip to pick — the background picker and an agenda column's colour; `data-selected` draws the tick). **`x-forms.dropdown` is the one menu in the app**: a new menu is that component, never another open/close script.
- Outside `x-forms.*`: `<x-avatar :src :initials>` — read-only avatar (photo or initials), used in the header, in the team list and anywhere else identity shows up; `<x-section-title>` — the heading of a section on any content-heavy page (see below); `<x-dialog-header>` — the top of anything loaded into `#main-modal` or `#side-panel` (title, optional `eyebrow`, and the × — `closes="panel"` for the side panel), which `inline-message.js` also relies on; `<x-alert-modal>` and `<x-loading-dots>`, rendered by the layouts.
- JS modules: `form-controls` (stepper + tag-toggle + file dropzone, hooks `data-ak-stepper` / `data-ak-tag-toggle` / `data-ak-dropzone`) and `header` (the `x-forms.dropdown` placement, the header menu's filter and the `#wash-swatch-row` background picker, persisted in `localStorage`). The header's own menus are native popovers too, opened by `popovertarget`.
- Background customization is the color (wash) picker in the account popover, in the header.
- Showcase of the real components: `reference/kit.blade.php`, served at `/components` behind `EnsureSuperadmin`. The two static mockups that used to sit beside it (`reference/{clientes,components}.blade.php`) are gone — they were public, carried their own isolated CSS and a script from unpkg, and outlived the screens they were references for. Prototype on a branch instead.

### Content-heavy screens read like a notebook page, not a dashboard of boxes

A screen whose job is to be *read* — a customer's profile, a summary, anything
that's mostly prose and facts about one record — is a blank page, not a grid
of `rounded-card border` widgets stacked in a sidebar. Content flows top to
bottom in one column, in the order a person would actually ask the questions:
who is this, how do I reach them, what do we know, what's next. A heading and
spacing are the section break — not a box.

Concretely:
- No `rounded-card border border-line bg-surface p-card` wrapper around a
  section just because it's "a card" conceptually. One section ends and the
  next begins with a heading and vertical spacing, not a border.
- **The heading is always `<x-section-title>`** — never hand-written classes.
  It draws a marker-pen underline (`border-b-3 border-b-bad-line/90`) and
  carries **no background of its own**: the one moment a title gets a fill is
  the `animate-section-flash` `section-nav.js` puts on it when someone picks
  that section in "Nesta página", and a heading painted all the time has
  nothing left to say at that moment. The component also owns the
  `data-section-title` hook the scroll-spy looks for, which is the other half
  of why it is not copied by hand.
- Rules between sections are the exception, not the rhythm — prefer none at
  all. Repetition of `border-t border-line` is what turns a page back into a
  stack of boxes; the heading and the vertical space already separate.
- Spend the one moment of visual weight on the single most actionable line in
  the whole page — `border-l-[3px] border-accent` plus a `bg-accent-soft` fill.
  Never more than one per page: if everything is called out, nothing is. On a
  customer it is the `O que fazer agora` panel, and only when the verdict is
  one that asks for something: `esperar` is a correct answer rather than a
  warning, and colouring it would teach people to read silence as a problem to
  fix.
- "No boxes" is not "no color." Section *labels* that carry meaning use the
  matching semantic token directly on the text (`text-good` for "A favor"/
  "Fazer", `text-hot` for "Atenção", `text-bad` for "Evitar") —
  color is how the page separates key information without adding a border.
  Small semantic facts (won/lost, a stage) still get their own filled pill
  (`bg-good-soft text-good`, `CustomerStage::badgeClasses()`), just not a
  full-width box.
- An empty state that needs the person to act (nothing generated yet, a
  failed generation) is the one place a light tinted banner is right —
  `rounded-field border border-{tone}-line bg-{tone}-soft px-4 py-3` with an
  icon, the same idiom as the dashboard's WhatsApp-disconnected banner. An
  empty state with nothing to do about it (an empty task list) stays plain
  text — the banner is for "you should act," not decoration.
- The same applies to a list of many records (customers, team members, WhatsApp
  numbers): no `rounded-card border` wrapped around the whole list either. Rows
  sit directly on the page, separated only by `border-t border-line`, grouped
  under a plain label when grouping earns its place (e.g. "Aguardando você").
  The genuine exception is UI that is a grid of distinct peer items by design
  — the dashboard's stat strip, a dock-style tool overview — where the boxes
  *are* the content, not a container around it.
- Reference: `resources/views/components/customers/profile.blade.php` (a
  customer, which only ever shows in the side panel) and its partials
  (`resources/views/customers/partials/`: `conversation-insight.blade.php`,
  `highlights.blade.php`, `agenda.blade.php`) and
  `resources/views/companies/partials/customers.blade.php` — use them as the
  template for the next content-heavy page or list. The customer list is the one framed list,
  because it is not a page of rows: it is the customer palette, a search with
  its results and a preview (`x-customers.palette`), drawn the same inline on
  `/customers` as in its dialog.

### Styling — Tailwind only, no component CSS

This project uses Tailwind + Blade Components: **do not create custom CSS classes to style components** (nothing like `.hdr`, `.opt`, `.ss-trigger`). A component's entire appearance lives inline, in utilities, in its own Blade file — each component carries its own set of Tailwind classes.

- Prefer native variants over toggling classes from JS:
  - Hidden inputs (checkbox/radio/switch): mark the `<input>` with `peer` and style its siblings with `peer-checked:`/`peer-focus-visible:`.
  - Container state when a descendant is checked: `has-[:checked]:` on the parent element.
  - JS-controlled state (open/selected/dragging): do not `classList.toggle('some-class-name')` — toggle a `data-*` attribute instead (e.g. `data-open="true"`, `data-selected="true"`) and style it with `data-[open=true]:opacity-100` directly on the element, or `group-data-[open=true]/name:` on descendants (with `group/name` on the ancestor).
  - `outline`, `shadow`, `translate`, `scale` and friends compose automatically across utilities — no raw `transform:` needed.
- Colors/radii/fonts always use the `@theme` tokens (`bg-accent-soft`, `text-muted`, `rounded-field`, `font-display`, etc.) — never hard-code a hex that is already registered as a token.
- If something genuinely cannot be expressed as a utility (e.g. custom `@keyframes`), register it in `resources/css/app.css` inside `@theme` as `--animate-*` plus the matching `@keyframes` — never create a new file in `resources/css/components/`.
- `resources/css/components/` holds only `scrollbar.css` — what the native scrollbar requires through plain CSS selectors (utilities alone cannot do it). Do not add another file there for a new component.

## JavaScript — use modules before creating new ones

Before writing any new JS behavior, check if an existing module in `resources/js/modules/` already handles it. The project has modules for: show/hide (toggle), side panel, modal, AJAX form submission, auto-submit, inline edit, smart select, filters, polling, copying to the clipboard, input masks, and more. `FrontendContractTest` refuses a module nothing imports and a `data-ak-*` hook nothing reads — twenty dead modules once sat here, each documented as something the app could do.

Only create a new module when the behavior is genuinely not covered. When creating one, follow the delegation pattern:

```js
// Prefer pure event delegation (no init() guard needed)
document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-ak-my-thing]')
    if (!trigger) return
    // handle
})

export function init() {} // no-op — keeps globalModules interface
```

For modules that need per-element initialization (e.g. mounting a library instance), use WeakSet:

```js
const initialized = new WeakSet()
export function init() {
    document.querySelectorAll('[data-ak-my-thing]').forEach((el) => {
        if (initialized.has(el)) return
        initialized.add(el)
        // initialize
    })
}
```

Register new modules in `window.globalModules` in `app.js`.

After slot updates, prefer re-initializing only the affected modules instead of all:

```js
// Re-initialize everything (called automatically after slot updates)
window.initAllModules()

// Preferred after partial updates — only re-init what's needed
window.initListOfModules(['toggle', 'fileUpload'])
```

## data-ak-* attribute reference

All JS hooks use the `data-ak-*` prefix. Internal slots (`data-spinner`, `data-label`, `data-content`) are private to their component and exempt.

| Attribute | Module | Description |
|---|---|---|
| `data-ak-ajax="form-id"` | `ajax-post.js` | Triggers AJAX form submission on click |
| `data-ak-action="url"` | `ajax-post.js` | POST destination URL |
| `data-ak-toggle="element-id"` | `toggle.js` | ID of the element to toggle — or several, space-separated (a row and its edit form) |
| `data-ak-toggle-classes="cls"` | `toggle.js` | Classes to toggle on each target (`hidden`; `hidden flex` on a flex element) — click only |
| `data-ak-panel-open` | `side-panel.js` | Opens `#side-panel` |
| `data-ak-panel-url="url"` | `side-panel.js` | URL to fetch content from |
| `data-ak-panel-close` | `side-panel.js` | Closes `#side-panel` and clears content |
| `data-ak-panel-overlay="false"` | `side-panel.js` | Open without overlay |
| `data-ak-panel-size="wide"` | `side-panel.js` | On a `data-ak-panel-open`: the panel's width, written to `data-size` on `#side-panel` and drawn by `data-[size=wide]:md:w-3/4` there — 3/4 of the screen from `md`, the whole of it below. `wide` is a customer (`customers.panel`). Set on every open and left on close, so the panel keeps its width while it slides out. Closing an open panel fires `ak:panel-closed` on the document. |
| `data-ak-panel-href="url"` | `side-panel.js` | On a `data-ak-panel-open`: the address the panel stands for. Pushed into the bar on open (replaced, if a panel with an address is already open — one entry however many customers it shows), so Back closes it, Forward reopens it and a reload or a copied link returns to it; the × closes it by going back. Written by `<x-customers.link>`, never by hand. |
| `data-ak-customer-palette="url"` | `customer-palette.js` | Root of `<x-customers.palette>` — the customer list as a command palette, in `#customer-palette` and inline on `/customers`. Typing searches on the server (`url` is `customers.index`, which answers with the list slot), debounced; the arrows move `aria-selected` over `[data-palette-option]` and the field names it with `aria-activedescendant`; the pane beside the list fetches the highlighted row's `data-preview-url` once and keeps it; Enter clicks the highlighted row, which is an `<x-customers.link>`, and side-panel.js closes the dialog on the way. When the panel over `/customers` closes, the list redraws itself (a rename) keeping its highlighted row. |
| `data-ak-customer-palette-open="url"` | `customer-palette.js` | The menu's "Clientes": opens `#customer-palette` with `url`'s content instead of following the link (a modified click still does). ⌘K / Ctrl+K does the same from any screen — both, on every system; the footer's hint names the one the visitor's keyboard has (`Macintosh` in the User-Agent: ⌘K, otherwise Ctrl K). On `/customers` both focus the palette that is the page. |
| `data-ak-modal-open="modal-id"` (+ `data-ak-modal-url`) | `modal.js` | Opens `#main-modal` (or another dialog id) and fills it via `Modal.loadFromURLAndOpen` — same naming as `data-ak-panel-open`/`data-ak-panel-url`, for a `<dialog>` instead of the side panel. |
| `data-ak-modal-autoopen` | `modal.js` | On a `data-ak-modal-open` trigger: opens it as the page arrives, once per page load and never from `init()`, so a slot re-render carrying it again reopens nothing. The server sends it once — the WhatsApp setup on a person's first visit to their home (`users.whatsapp_setup_offered_at`) — and `slot()` never does. |
| `data-ak-filters='{"formId":"…"}'` | `execute-filters.js` | JSON config for filter execution. `reset: ["filter[x]"]` clears those fields first, so a new search on the customer timeline drops what "Ver mais" had opened (`filter[shown]`) |
| `data-ak-avatar` | `avatar.js` | Root of the avatar picker — emitted by `<x-forms.avatar>`. Opening the picker from the circle is a native `<label>`; the module only does the preview (`FileReader`), the "Trocar" button and the remove button. State lives in `data-has-image`, styled through `group-data-[…]/av:`. Pure delegation. |
| `data-ak-dropdown` | `header.js` | Panel of `<x-forms.dropdown>` — a native `popover` (top layer, so no ancestor's `overflow-hidden` clips it; outside click and Esc come from the browser). The module only places it under its `popovertarget` trigger, by `data-align` (`start`\|`end`), in a capturing `beforetoggle` listener at module level. Pure delegation. |
| `data-ak-auto-submit` | `auto-submit.js` | Submits the enclosing form the moment the control changes — a lone switch, the avatar, the organization logo. The one copy: a file input with no file picked is skipped. Pure delegation. |
| `data-ak-copy-text="text"` (+ `data-ak-copy-message`) | `copy-text.js` | Copies the value to the clipboard and flashes "Copiado!" on the button's label. With `data-ak-copy-message` it says that sentence in a message bar instead (inline in an open modal, `#focus-modal` included, a toast otherwise) and leaves the trigger untouched — which is what lets a non-button, like the linked-device code itself, be a trigger. |
| `data-ak-mask="phone"` | `mask.js` | Input mask on an `<input>` (any `x-forms.input`; `mask` prop on `x-forms.inline-edit`). Presets `phone`, `whatsapp` (keeps the 55 — the column is matched against Meta's numbers), `cpf`, `cnpj` (alphanumeric since 2026 — letters in the first twelve positions, like `App\Support\Cnpj`), `document`, `cep`, `date`, `time`, `money`; otherwise a pattern of `9` (digit) and `A` (letter or digit). Never on a native `type="date"`/`"time"`. Written in-house, no package. |
| `data-ak-smart-select` (+ `data-multiple`) | `smart-select.js` | Single/multiple smart select with search — emitted by `<x-forms.smart-select>`. State lives in the DOM (`aria-selected` on the `[data-ss-option]`s); JS syncs the display/chips and the hidden inputs. Pure delegation. |
| `data-ak-wa-signup="{json}"` | `whatsapp-signup.js` | Root of Embedded Signup: appId, configId, graphVersion and the session/completion/history URLs. Read in `init()`. While Meta's popup is open the module sets `data-signup-open="true"` on it — kept across a re-render — and the flow swaps to its waiting screen with `group-data-[signup-open=true]/signup:`, so no markup is built in JS. Only one per document: the module reads the first it finds, so the setup card on the home carries none |
| `data-ak-wa-signup-start` | `whatsapp-signup.js` | The Conectar button. It starts out `disabled` while the organization has not decided about the history — what enables it is the server's 200, never the JS on its own |
| `data-ak-wa-history-choices` | `whatsapp-signup.js` | Container for the LGPD decision radios. Checking one saves immediately (`PATCH`), and the response returns the card as a slot — the JS does not re-render anything |
| `data-ak-inline-edit` (+ `data-placeholder`, `data-empty`, `data-mode`, `data-error`, `data-rejected`, `data-pending`) | `inline-edit.js` | Root of `<x-forms.inline-edit>` — click the text and it stays exactly where it is, on a tinted fill with an accent rule under it. **No confirm button:** Enter or leaving the field saves, Escape or the × reverts. It has no size of its own — `font: inherit` plus a mirror span, see the component. The current value lives in the display span's `data-value`, never in its text: an empty field shows `data-placeholder` instead, and reading that back would put the placeholder into the input. Saving goes through the normal `data-ak-ajax` flow via a hidden **submit** button; the display is swapped from `inlineValue` (see the response shape) or from what was typed. A refusal is caught with `ak:ajax-error` and shown under the field. Pure delegation. |
| `data-ak-step-progress="name"` (+ `data-ak-step-key` on each part) | `step-progress.js` | Root of a flow whose parts change state (the WhatsApp setup). Marks `data-entered="true"` only on the keys that were not on screen the last time this flow was seen (memory + sessionStorage, so a reload counts), and the Blade animates with `motion-safe:data-[entered=true]:animate-step-*`. A key names what the part *says* (`screen:history`, `history:0`), so a poll that re-renders the same state animates nothing. First sight in a session animates nothing either. |
| `data-ak-check-all="field[]"` | `check-all.js` | On the label of an `x-forms.checkbox`: ticks or clears every `field[]` checkbox in the same form, and follows them back (ticked only while all are). Pure delegation. |
| `data-ak-poll-slot` (+ `data-status`, `data-poll-url`) | `poll-slot.js` | Marks an updatable slot as backed by an async job (`Seu perfil de vendas`, `Quem é o cliente`): while `data-status` is `pending`/`processing`, polls `data-poll-url` every 3s and applies the returned `updatableSlots` the normal way. The re-rendered element re-arms polling on its own if still pending — no manual restart needed. Stops arming once status leaves pending/processing. |
| `data-ak-follow-up-queue` | `follow-up-queue.js` | Root of "Para decidir hoje" on the home. Every card is in the markup; the module only sets which one shows (`data-state` on `[data-queue-card]`: `current`/`leaving`/`entering`/`hidden`) and how each page of the pile under it is drawn (`data-look` on `[data-queue-pick]`: `front`, `edge1`, `edge2`, `tucked`, `self`, or `open` while the pile is laid out as a list). It reorders the rows that are there and never builds one. The pile opens on mouse hover (`pointerType === 'mouse'` — a tap leaves `:hover` behind), on keyboard focus (`:focus-visible`, so a clicked row does not hold it open), and on a touch screen with the first tap, the second one picking (`data-open="tap"`, which is also what shows "Fechar lista"). Answering is ordinary `data-ak-ajax`, and the response is the slot again. |
| `data-ak-entry-toggle="ID"` / `data-ak-entry-edited="ID"` | `agenda-entry.js` | On the box that finishes an agenda entry (`x-agenda.check`, the modal's Concluir) and on the modal's fields edited in place (the `x-forms.inline-edit` root; only the press of its hidden submit counts). The box flips `data-done` on every `[data-entry-id="ID"]` at once and, when it finishes, throws confetti from the press (`celebrate.js`); both remember the id for a few seconds, and when the slot comes back `init()` marks the new row `data-just="done"`, `"undone"` or `"edited"` once, which the Blade animates (`motion-safe:data-[just=done]:animate-entry-done`, the check's `animate-entry-check`). Delegated in the **capture** phase: `ajax-post.js` stops a `data-ak-ajax` click at `<body>`, so a bubbling `document` listener never hears one. |
| `data-ak-message-label="KEY"` | `message-label.js` | An empty pill on an entry (`x-agenda.message-label`, `KEY` = `Agenda\MessageLabel::key()`). A response carrying `messageLabel: "KEY"` has its `message` written into every such pill, in the toast's tone, instead of the toast — after the slots are back, since they carry the pills; it fades on its own. No pill on the page, and `ajax-post.js` falls back to the toast. |
| `data-ak-lane="COLUMN"` (+ `data-lane`, `data-lane-default`) / `data-ak-lane-color="COLOR"` / `data-ak-lane-reset` | `agenda-lanes.js` | An agenda board column (`x-agenda.lane`), the swatches in its ⋮ menu and its "Cor padrão". A pick sets `data-lane` — every colour is already a `data-[lane=…]` variant on the column (`App\Enums\LaneColor`) — ticks the swatch and keeps column → colour in `localStorage` (`akop.agenda-lanes`), like the background; reset forgets it. `init()` puts the stored choices back after each redraw, ignoring a colour the column does not offer. |
| `data-ak-identity` (+ `data-identity-anchor`, `data-identity-toggle`) | `customer-identity.js` | The header of a customer's panel (`x-customers.identity-bar` in its `lead` slot). Sets `data-stuck="true"` once the row with the name (`data-identity-anchor`, inside `[data-panel-scroll]`) has scrolled out of the panel, and the header swaps "Cliente" for the photo and the name. The name is `data-identity-toggle`: it flips `data-open`, which drops the read-only registration data over the content, and folds back by itself `FOLD_AFTER` px further down than where it was opened (counted from the highest point reached while open) and whenever the name is on screen again. State lives on the header, so a redraw of the slot after an edit leaves it as it was. Styled with `group-data-[stuck=true]/identity:` / `group-data-[open=true]/identity:`. |
| `data-ak-history-link="interaction-ID"` | `history-link.js` | On a "ver no histórico" link: when the message's row (`#interaction-ID`) is already on the page it scrolls there and marks it (`data-focus="true"`) instead of navigating; when it is not, the click is left alone and the link's own address (`filter[around]`) asks the server for the window around that message. Pure delegation. |
| `data-ak-follow-up-send="button-id"` | `follow-up-queue.js` | On the `wa.me` link of a card: lets the link open (new tab, the seller's own app — native, so free) and presses the hidden `data-ak-ajax` button it names, which records the answer — on a click, and on a middle click (`auxclick` with `button === 1`, which opens a tab and fires no `click`; a right-click records nothing). A link cannot carry `data-ak-ajax` itself: `ajax-post.js` cancels the click, and the chat would never open. |

### A link out to WhatsApp opens in a new tab

Every `wa.me` link is an `<a target="_blank" rel="noopener noreferrer">` —
`<x-forms.button href="…">` when it has to look like a button. The page it
leaves is usually waiting on what happens over there: the sign-in page polls
for the `LOGIN` reply, the profile for the pairing, and a link that replaces
them loses that moment along with the person's place in AKOP Pro. A link is an
`<a>`, never a script that navigates: `data-ak-url` was one, and its
`location.replace()` also took the page out of the history, so Back skipped
it. It is gone. `Tests\Concerns\AssertsWhatsAppLinks` parses each page that
carries a `wa.me` link and refuses one without `target="_blank"`.

## AJAX — form submission

The `ajax-post.js` module intercepts **clicks** on `[data-ak-ajax]` and also the form's **submit** (Enter or a native submit), preventing the native submission in both cases.

```html
<form id="my-form">
    @csrf
    <!-- fields -->
</form>

<x-forms.button data-ak-ajax="my-form" data-ak-action="{{ route('my.route') }}">
    Salvar
</x-forms.button>
```

No `onsubmit` on the form is needed — and no `data-spinner`/`data-label` either:
`<x-forms.button>` emits both and wraps the slot in `data-label`.

### A full-height page needs `min-h-0` on every flex child in the chain

`<x-layouts.layout full-height>` makes `main` a fixed-height flex column so a
board can fill the window and scroll inside itself. What defeats it silently is
that **a flex child's default minimum size is its content**: without `min-h-0`
at every level between `main` and the scrolling element, the child refuses to
shrink, grows to fit its tallest content, and pushes the page past the fold —
with the fixed height still on `main` and nothing to show for it.

The agenda is the reference: `main` (height) → page wrapper (`min-h-0 flex-1`) →
board root (`h-full min-h-0`) → column row (`min-h-0 flex-1`) → column
(`h-full`) → the day's scrollport (`min-h-0 flex-1 overflow-y-auto`).

### A class name assembled in JS is not in the stylesheet

Tailwind keeps a utility only if it can *see* the class in a scanned file. A
class built at runtime — `'bg-' + tone + '-soft'`, or a string concatenated in a
JS module — is purged, and the element renders with no styling at all: no error,
nothing in the console, and a passing test suite.

Where a component's look varies at runtime, write every variant out in the
Blade and let the JS pick between them. `components/toast-bar.blade.php` is the
reference: the four tones are `data-tone-success="bg-good-soft border-good-line
text-good-ink"` and so on, and `toast.js` only reads the attribute. That also
puts the palette in a template with the rest of the design system rather than
in a script.

`ToastBarTest` asserts the four attributes are present, because nothing else
would notice them going.

### Filled tones need their own text color

`--color-good` and friends are calibrated as an **icon and border** color on
white. Over their own `-soft` tint they land near 3:1 — fine for a 15px check
mark, not fine for a sentence. `--color-good-ink` / `-bad-ink` / `-hot-ink` /
`-accent-ink` are the same hues taken dark enough to read as body copy, and are
what any block that fills itself with a tone and then writes inside it should
use.

### An inline edit is the text, not a box around it

`x-forms.inline-edit` is the one control that must not look like a control. It
was built out of `x-forms.input` — 40px tall, `w-64`, `text-sm`, with a confirm
and a cancel button beside it — and that gave it a size of its own, which is
wrong in both directions at once: against the customer's 25px name it rendered
*smaller* than the text it replaced, and against a phone number in the fact row
it was 344×40 where the value was 108×21, so clicking a field pushed the whole
row down a line.

Three rules keep it that way, and `InlineEditComponentTest` holds each one:

- **The input inherits.** `font: inherit` in app.css and `text-inherit` in the
  Blade — no `text-sm`, no height, no width. Its width comes from a mirror span
  measured against its own computed typography (`field-sizing: content` will
  replace that whole mechanism once Firefox ships it).
- **Edit state is a fill *and* a rule.** A tint alone cannot be it: the house
  idiom for "this text is editable" is already `hover:bg-accent-soft`, so a
  tint-only edit state would be indistinguishable from hovering. The
  `inset 0 -2px` accent rule is the difference, and it is also the focus
  indicator — which is why the input suppresses the global `:focus-visible`
  glow rather than adding a second one.
- **Saving is Enter or blur, and the × listens on `pointerdown`.** Not `click`:
  blur fires first, so a `click` handler would let the save go out before the
  cancel arrived, and the button would do the opposite of what it says —
  intermittently, depending on how fast the response came back.

Two more shapes, both from the agenda entry's modal: **`multiline`** is a
textarea that grows with its text, where Enter is a new line and the save is
leaving the field or Ctrl/⌘+Enter; **`display`** is the text a value reads as
when the two differ (a date), kept when an edit is dropped and replaced by the
response's `inlineDisplay` after a save. `method` sets the verb (PATCH by
default) for a resource whose PATCH already means something else, and the
default slot carries extra hidden inputs into the field's own form.

A rejected save comes back into edit mode with the typed value still there and
the server's own sentence under the field, never a modal. `ajax-post.js` fires a
**cancelable** `ak:ajax-error` on the button for this; calling `preventDefault()`
on it is what suppresses the "Atenção" dialog. Any other control can use the
same hook — everything that does not listen keeps the modal it always had.

### Never pass `type="button"` on a button with `data-ak-ajax`

The click keeps working, but **Enter stops working**, with no visible error. The
cause is the HTML, not the module: implicit submission (Enter in a field) only
happens if the form has a **submit** button — and with no `submit` there is no
`submit` event, so the `ajax-post.js` listener never runs.

```blade
{{-- ✅ the default: with no `type`, the component already uses submit --}}
<x-forms.button data-ak-ajax="my-form" data-ak-action="{{ route('x') }}">Salvar</x-forms.button>

{{-- ❌ Enter dies silently --}}
<x-forms.button type="button" data-ak-ajax="my-form" data-ak-action="{{ route('x') }}">Salvar</x-forms.button>
```

**Button outside the form** (a side panel footer, for example): associate it
through the `form` attribute, which is what makes Enter reach `ajax-post.js`.

```blade
<form id="number-form"> ... </form>

<x-forms.button form="number-form" data-ak-ajax="number-form" data-ak-action="{{ route('x') }}">Salvar</x-forms.button>
```

`type="button"` is still right on an action button with no fields — like the
"limpar registro" one in `whatsapp/partials/api-log.blade.php`, or the "Enviar
para" one in `organization/panels/member.blade.php`, where there is nothing to
submit with Enter.

This shipped broken on three guest screens before anyone noticed, and the reason
is worth keeping: the browser submits a *single-field* form on Enter regardless,
so `forgot-password` had **no symptom** while `register` (4 fields) and
`reset-password` (3) went silent — which is what made it read as intermittent.
`PublicPagesTest::test_the_ajax_button_on_a_guest_form_is_a_submit` now guards all
four guest forms.

## AJAX and Updatable Slots

Use updatable slots when content can change dynamically after a user action (e.g., a list updated by a modal or side panel). Do **not** use for simple one-way forms like login, registration, or password reset — a redirect is enough there.

**When to use slots:**
- A list/table that can be edited via a popup or panel
- A widget (e.g., header counter) that reflects a mutation
- Any partial that needs to reflect server state without a full reload

**When NOT to use slots:**
- Login, registration, password reset
- Single-step forms that always redirect after success
- Static content that never changes after load

**Pattern:**

**The component owns the slot id.** Never write the literal id in the Blade file: declare `SLOT_ID` on
the component and inject it into the view. The id shows up in two places (the element's `id=` attribute
and the JSON the controller returns) and they *must* match — if they diverge, the AJAX replaces an
element that does not exist and the region simply stops updating, **with no error, no exception,
nothing in the log**.

```php
// View Component: owns the id, and slot() renders the region's new HTML
class Index extends Component
{
    use Renderable;

    public const SLOT_ID = 'users-index-slot';

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    public function render()
    {
        return view('users.partials.index', ['slotId' => static::SLOT_ID]);
    }
}
```

```html
<!-- Blade: the id comes from the component, never typed by hand -->
<div id="{{ $slotId }}">
    @foreach ($users as $user) ... @endforeach
</div>

<!-- Button that triggers AJAX — always use x-forms.button, never raw <button> -->
<x-forms.button data-ak-ajax="my-form" data-ak-action="{{ route('users.store') }}">
    Salvar
</x-forms.button>
```

```php
// Controller: return slot(s) after mutation
return response()->json([
    'message'        => 'Salvo com sucesso.',
    'updatableSlots' => [Users\Index::slot()],
]);
```

Render methods live on **View Components** (via the `Renderable` trait), never on Models.

Because the partial now depends on `$slotId`, it can only be rendered **by the component** — never
through `@include`. That is already the project's general rule (prefer `<x-...>` over `@include`).

`tests/Feature/UpdatableSlotTest.php` covers every component with a slot: it guarantees that the
rendered HTML carries the declared `SLOT_ID` and that `toSlot()` returns that same id. When creating a
new component with a slot, add it to `componentProvider()`.

If the same HTML needs to replace two elements (e.g. a widget in the header and in the sidebar), pass
the ids separated by `|` — it is the only case where `toSlot()` takes an argument:

```php
public static function slot(): array
{
    return (new static)->toSlot(static::SLOT_ID.'|sidebar-widget-slot');
}
```

### Never let the JSON response for a filter/search URL be cacheable

`execute-filters.js` pushes the *current* filter URL into the address bar via `history.replaceState(null, null, newUrl)` — and that `newUrl` is exactly the same path + query string that the AJAX `fetch()` immediately requests afterwards. The controller for that route serves either HTML or JSON from that *same* URL depending on `$request->wantsJson()`.

Because the URL is identical for both requests and there's no `Vary: Accept`, the browser has no reason to keep the JSON response separate from the HTML document in its cache. In practice: apply a filter (URL updates via `replaceState`, page updates via AJAX) → navigate to a real page (e.g. a record's detail view) → hit **Back**. If the browser serves that history entry from HTTP cache instead of bfcache, it can return the cached JSON response, and the user sees raw `{"updatableSlots": [...]}` instead of the rendered page.

The fix is global, not per-controller: `App\Http\Middleware\PreventJsonResponseCaching` is registered on the `web` middleware group in `bootstrap/app.php` and sets `Cache-Control: no-store, private` on any response whose `Content-Type` contains `json`. This automatically covers every controller that already follows the "same route, HTML or JSON by `Accept` header" pattern — no need to touch individual actions, including new ones added later.

As defense in depth, `execute-filters.js` also registers a delegated `submit` listener (at module load, not inside `init()`) that calls `e.preventDefault()` on any form containing a `[data-ak-filters]` element. Filter forms have no `method`/`action` and rely entirely on `keypress`/`change`/`click` listeners — without this, pressing Enter in a filter field can trigger a native form submit (GET to the current URL), bypassing the AJAX flow.

## AJAX response shape

```json
{
    "message": "...",
    "title": "...",
    "type": "success|warning|error",
    "updatableSlots": [{ "id": "element-id", "content": "<html>" }],
    "redirect": "/url",
    "goToURL": "/url",
    "modalIdToClose": "modal-id",
    "closeSidePanel": true,
    "inlineValue": "5520999998888",
    "inlineDisplay": "Sexta-feira, 04/09",
    "messageLabel": "entry-12",
    "reload": 1
}
```

All fields optional. `Toast`, `Modal` and `SidePanel` are global singletons — no import needed.

**`message` and `title` are text, and the client renders them with
`textContent`.** They are assembled server-side out of user data
(`$member->name.' saiu da equipe.'`), so a client parsing them as markup makes
somebody's own name an injection point on the app's origin. Never put HTML in
either field to work around it — content that really is markup goes through
`Modal.loadFromURLAndOpen`/the side panel, where it is a rendered Blade view.
This is the same reasoning as "the server's response is not executed as code on
the client": the contract carries facts, never things for the browser to
interpret.

`inlineValue` is read only by `x-forms.inline-edit`: what the server actually stored, when that is
not what was typed. A WhatsApp number saved as `+55 (20) 99999-8888` is stored as digits, and without
it the field would go on displaying the typed spelling until the next reload. Omit it whenever the
value round-trips unchanged — the editor then keeps what the person typed.

`inlineDisplay` goes with it for a field whose value and words differ — an
agenda entry's day is stored `2026-09-04` and reads "Sexta-feira, 04/09"
(`display` on the component). `messageLabel` names where the `message` is said
instead of the toast: an `x-agenda.message-label` on the entry the action was
about (see `data-ak-message-label`).

The controller declares **intent**, never the side effect that produces it. To close the side panel
after saving, use `'closeSidePanel' => true` — never return JS that simulates a click on the overlay
(`document.getElementById('side-panel-overlay')?.click()`): that couples the controller to a layout id
and breaks silently if the Blade changes. There is no `js` field in the contract: the server's response
is **not** executed as code on the client, and must not go back to being.

## Blade components

Use custom form components instead of raw HTML — **never use `<button>` directly**:
`<x-forms.input>`, `<x-forms.textarea>`, `<x-forms.button>`, `<x-forms.label>`, `<x-forms.file>`, `<x-forms.checkbox>`, `<x-forms.radio-group>`, `<x-forms.radio>`

The `<x-forms.button>` component handles the `data-spinner` / `data-label` pattern internally and accepts an optional `type` attribute (default: `submit`):

```html
<x-forms.button>Salvar</x-forms.button>
<x-forms.button data-ak-ajax="form-id" data-ak-action="/url">Salvar</x-forms.button>
```

Do not pass `type="button"` together with `data-ak-ajax` — that kills Enter
silently. See "Never pass `type=\"button\"`…" in the form submission section.

Icons: `<x-heroicon-o-home class="w-5 h-5" />` (outline) or `<x-heroicon-s-home />` (solid).

## Global layout (`layout.blade.php`)

The main layout (light theme) permanently includes the following shells — **do not recreate them on individual pages**:

- Fixed, permanently transparent `#app-header` (Menu, brand mark, account — one grid) + their native popovers — nothing about it reacts to scroll (the `header` JS module)
- The breadcrumb row (`[data-navbar-row]`), a fixed band directly under the header, and below it `[data-page-scroll]` — **the only thing that scrolls**. The window itself never does (`overflow-hidden` on body), so anything that listens for scroll listens on `[data-page-scroll]` (see `section-nav.js`), and `sticky`/`scroll-mt-*` inside a page measure from the bottom of the breadcrumb row, not from the viewport. The row's wrapper and `[data-page-scroll]` both carry `[scrollbar-gutter:stable]` so they center on the same width — drop either and the row sits half a scrollbar to the right of the content
- `#alert-modal` (`<x-alert-modal>`, in every layout) — `Modal.loadAlert({...})`
- `#main-modal` — `Modal.loadFromURLAndOpen('main-modal', url)`
- `#customer-palette` — the customer palette's dialog, hung from the top rather than centred; opened by `data-ak-customer-palette-open` and ⌘K (`customer-palette.js`), never by hand
- `#focus-modal` — the same shell, wide and two-column (the whole screen on a phone), for a flow laid out like a checkout: what the step is about on the left, the one thing to do on the right. `Modal.loadFromURLAndOpen('focus-modal', url)`; the WhatsApp setup is what opens there
- `#toast-container` — `Toast.show(msg)` / `Toast.open({...})`
- `#side-panel` — generic side panel, content via AJAX — or drawn open by the server through the layout's `panel` slot (`<x-slot:panel size="wide" closes-to="/url">`), which is what a customer's address is

## Side Panel

Generic shell in `layout.blade.php`. Content is loaded via AJAX on open — or drawn by the server, open, through the layout's `panel` slot — and **always cleared on close** (it goes back to the three-dot loading placeholder).

```html
{{-- Open with overlay (default) --}}
<button data-ak-panel-open data-ak-panel-url="{{ route('my.route.panel') }}">
    Abrir
</button>

{{-- Open without overlay --}}
<button data-ak-panel-open data-ak-panel-url="{{ route('my.route.panel') }}" data-ak-panel-overlay="false">
    Abrir sem overlay
</button>

{{-- Close from inside the injected content --}}
<button data-ak-panel-close>Fechar</button>
```

The overlay (when visible) also closes the panel when clicked.

Esc closes it too, except from inside a field (where Esc is the field's) or
with a dialog or a menu in front of it. An opener inside a `<dialog>` closes
that dialog first, since the panel would open behind the top layer; a
modified click on an opener that is a link is left to the browser.

After AJAX content lands, focus moves to its `[data-panel-scroll]` (the
scrolling body of the content, `tabindex="-1"`), so the keyboard scrolls what
is in the panel; closing gives the focus back to what had it. When a modal is
still open — the palette a row was picked from, mid-way through its closing
animation — the focus waits for its `close`: everything outside an open modal
is inert, so it would be refused, and the dialog would then hand it back to
whatever had it before.

While the overlay is up, what it covers (`[data-under-panel]`: the header band
and the page) is `inert`, so Tab stays in the panel. The layout draws it inert
from the first paint when it arrives with the panel open.

`[data-panel-content]`, the content's wrapper, is the container
`@container/panel`: content inside lays itself out by the panel's width
(`@4xl/panel:`) — header and body alike, which is why the container is the
wrapper and not something inside the scroll.

### A customer is the side panel, and only the side panel

There is no customer page. `/customers/{id}` is the customer list with that
customer's panel drawn open by the server (the layout's `panel` slot), so a
link pasted into WhatsApp, a notice or a new tab works with no script and an
`#interaction-…` anchor is found inside the panel; closing it sends the bar to
`/customers` (`closes-to`). Everywhere in the app a customer opens through
`<x-customers.link>`: the panel, wide (`data-ak-panel-size`), over the screen
it was pressed on, with the customer's address in the bar
(`data-ak-panel-href`). A new link to a customer is that component — never a
bare `route('customers.show')`, which would navigate away from where the
person was.

Inside the panel:

- **Layout follows the panel's width, not the window's** — `@4xl/panel:`
  container queries in `x-customers.profile`. Wide enough, "Nesta página" is
  the rail on the right and the content takes the rest; narrower, it is the
  pill in the panel's header, beside the link and the ×
  (`x-customers.section-nav-mobile in="panel"`) — never scrolled away, never
  over the content. The organization page shares the two navs on a page
  (`in="page"`: the sticky pill, `xl:`).
- **`section-nav.js` works per root**: the panel's `[data-panel-content]`
  (header and body — the pill is outside what scrolls) or the page's
  `[data-page-scroll]`. It follows the root's scroll container, looks sections
  up by id every time (they are slots, replaced whole) and scrolls the
  container on a click rather than following the `#anchor`, which would add a
  history entry per click to a panel whose address is in the bar.
- **A jump to an `#anchor` does not close the panel.** It adds a history entry
  at the panel's own address, with no state, and fires `popstate` as Back
  would; side-panel.js tells the two apart by the address.
- **A filter does not touch the address bar** (`execute-filters.js`): the URL
  is the panel's, or the page's under it.
- **A test reads the panel, not the page**: `->customerPanel()` on the
  response. The page under a customer's panel is the list, with every
  customer's name and — for their line's owner — their last message, so an
  assertion against the whole page sees the list too.

The endpoint must return `{ "content": "<html>" }`:
```php
return response()->json([
    'content' => view('module.panels.my-panel', $data)->render(),
]);
```

After injection, `initAllModules()` is called automatically. The `side-panel.js` listener sits at module level (outside `init()`), so `init()` is a no-op — multiple `initAllModules()` calls are safe.

## Modal

```js
// Simple alert (uses #alert-modal)
Modal.loadAlert({ title: 'Atenção', content: 'Mensagem', type: 'warning' })

// AJAX content (uses #main-modal)
Modal.loadFromURLAndOpen('main-modal', '/url')
// Endpoint returns: { "content": "<html>" }
```

Buttons with `data-close` inside any `<dialog>` close it automatically.

## Toast

```js
Toast.show('Salvo.')                   // success by default
Toast.show('Atenção.', 'warning')
Toast.open({ title: 'T', content: 'C', type: 'error' })
```
