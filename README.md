# Loop Popup Bridge for Elementor

Click any widget inside an Elementor Loop Grid item to open a shared Elementor Pro popup that is automatically populated with data from the post that was clicked.

- **Requires:** WordPress 6.0+, PHP 8.1+, Elementor, Elementor Pro
- **Tested with:** Elementor 4.3.5, Elementor Pro 4.3.2

---

## Overview

Elementor's Loop Grid widget repeats a template for every post in a query. The Loop Popup Bridge lets you turn any widget inside that template into a clickable trigger that opens a single shared popup and fills it with data specific to the post that was clicked — title, excerpt, featured image, permalink, custom fields, and more — without duplicating popups or touching Elementor core.

Every trigger also announces itself as `lpb:item-selected`, carrying the clicked post's **complete** data — every base field and every ACF field the post has, whether or not the popup displays them. See [The `lpb:item-selected` Event](#the-lpbitem-selected-event).

---

## Requirements

| Dependency | Requirement |
|---|---|
| WordPress | 6.0 |
| PHP | 8.1 |
| Elementor (free) | Required |
| Elementor Pro | Required for popup functionality |

---

## How It Works

### 1. Mark a Widget as a Trigger

Open any widget inside your Loop Item template in the Elementor editor. Under the **Advanced** tab, a **Loop Popup Bridge** section appears. Enable the toggle, choose a popup from the dropdown, and save.

This works for every widget type — legacy widgets (Button, Image, Text, etc.) and Elementor's newer atomic widgets (e-image, e-heading, e-button, etc.).

### 2. Populate the Popup with Dynamic Tags

Inside your popup, use the included dynamic tags to bind elements to the clicked post's data. Dynamic tags are available in fields that support the relevant dynamic tag category, such as text, link URL, image source, and Elementor Form hidden values.

| Dynamic Tag | Use In | Output |
|---|---|---|
| **Clicked Post Field** | Text / HTML widgets | Renders an inline `<span>` that JS replaces with the field value |
| **Clicked Post URL** | Link URL fields | Inserts a hash marker that JS replaces with the post permalink or custom URL |
| **Clicked Post Image** | Image source fields | Inserts a query-arg marker that JS replaces with the image URL |
| **Clicked Post Form Value** | Elementor Form hidden inputs; Atomic Form Input / Text area / Checkbox / Radio | Writes an `lpb-bind:` marker that JS replaces with the field value before submit |

**Available built-in fields:**

- `title` — post title (plain text)
- `excerpt` — post excerpt
- `content` — post content (HTML, sanitized via `wp_kses_post`)
- `permalink` — canonical URL
- `date` — publish date
- `modified` — last-modified date
- `post_type` — post type slug
- `id` — post ID
- `featured_image` — featured image URL, available in image-capable bindings
- `meta` — custom field value, selected from discovered ACF fields or entered manually by key

ACF fields are discovered automatically and grouped in the dynamic tag controls by field group location. Manual non-ACF meta keys must be allowed with the `lpb_allowed_meta_keys` filter before the REST endpoint will return them.

### 3. Click → Populate → Open

Post data is **always preloaded**, for every trigger, with no setting to configure. On page render, PHP builds the complete payload for every post a trigger points at and prints it into the footer:

```js
window.LoopPopupBridge.posts          // { [postId]: postData }  — full, including custom_meta
window.LoopPopupBridge.postMetaKeys   // { [postId]: { [key]: true } }  — what has been resolved
window.LoopPopupBridge.popupMetaKeys  // { [popupId]: [key, …] }  — what each popup binds
window.LoopPopupBridge.baseFields     // the canonical base field list, for the completeness check
```

**Complete means complete.** The payload is not assembled from what the popup binds. It carries every base field — `title`, `excerpt`, `content`, `permalink`, `featured_image`, `featured_image_alt`, `post_type`, `date`, `modified`, `categories` — and every custom field that belongs to the post, resolved from the post itself:

- every ACF field in a field group whose location rules match the post, **saved or not** (an unsaved field is present and empty, so the payload shape is the same for every post of a type);
- every ACF field ACF has a value stored for, even if its group no longer matches the post;
- every key opted in through `lpb_allowed_meta_keys`.

Nothing enumerates raw post meta, so internal WordPress and plugin keys (`_edit_lock`, `_elementor_data`, `_thumbnail_id`, …) are never exposed. Repeater and flexible-content **sub-fields** are reachable through their parent's value and are not hoisted into `custom_meta` as keys of their own.

So when a visitor clicks a trigger widget:

1. JavaScript reads the `data-lpb-post-id` and `data-lpb-popup-id` attributes on the wrapper.
2. `lpb:item-selected` is dispatched with the complete payload — **no network request**, and before the popup opens.
3. The Elementor Pro popup is opened via `elementorProFrontend.modules.popup.showPopup()`.
4. Every `[data-lpb-field]` placeholder inside the popup is replaced with the matching field value.

The REST endpoint is only reached for a trigger the page could not know about at render time — one inserted afterwards by Loop Grid infinite scroll or other AJAX. Those are preloaded too, by a `MutationObserver` that requests them as they appear.

**What the popup scan is still for.** Elementor Pro removes a popup's document from the page on init and keeps it as an HTML string until the popup's first open, so nothing client-side can read a popup's bindings before then. The plugin reads them from the popup's saved Elementor data instead. That used to be how a popup's ACF values got into the payload; it no longer is — the values are already there. Two things still depend on it:

- `popupMetaKeys`, which tells the frontend what a popup needs before it has ever been opened;
- the keys a popup binds that the post itself does not carry — an ACF field belonging to a *different* post type, or a key typed by hand that nobody allowlisted. Those resolve to an empty value, which is what lets the binding render its configured fallback instead of being treated as never-loaded and refetched on every open.

**Two blind spots**, both of which degrade gracefully: bindings that live in another document the scan cannot follow (global widgets, shortcode-rendered templates — plain **Template** widgets *are* followed), and keys injected at runtime by third-party code. The popup-show pass still reads the real DOM and fills anything missed a moment later. Use `lpb_popup_meta_keys` to have such keys preloaded anyway:

```php
add_filter('lpb_popup_meta_keys', function (array $keys, int $popup_id): array {
    if (1234 === $popup_id) {
        $keys[] = 'key_inside_a_global_widget';
    }
    return $keys;
}, 10, 2);
```

### Page weight

The payload is in the HTML, so its size is the page's size — and completeness costs more than a binding-driven payload did. Budget for it.

**`content` dominates.** It runs the whole `the_content` filter chain, which on an Elementor-built post means rendering a document: roughly **20 ms and 174 KB per entry**. Every other base field together comes to about 950 bytes. Before 1.9.0 it was inlined only when a popup bound the Content field; now it is always inlined, because a listener reads the payload at click time with no idea which popup is about to open.

On a loop of twenty Elementor-built posts that is around 3.5 MB of HTML and ~400 ms of render. If your loop posts are plain (no Elementor document behind them), `content` is a few KB and this is a non-issue.

**ACF fields are the second line item.** Every field on the post is read and serialised, including ones nothing displays. A wysiwyg field or a long repeater is the one to watch; a dozen ordinary text, date and URL fields are noise next to `content`.

**`lpb_preload_fields` is the lever.** Trim what the page inlines:

```php
// Drop content from the page; it is still fetched on demand.
add_filter('lpb_preload_fields', fn(array $fields, int $post_id): array
    => array_diff($fields, ['content']), 10, 2);
```

Trimming stays **safe**, and the guarantee is stronger than it used to be. A trimmed entry reports what it carries in `fields_loaded`, the frontend sees it is incomplete, and it fetches the full payload from REST **before** dispatching `lpb:item-selected`. So a listener never receives a partial object — the cost of trimming is one request on the first click of a post, not a hole in the event.

**`lpb_post_meta_keys` is the matching lever for custom fields:**

```php
// Keep the payload to the fields anything actually reads.
add_filter('lpb_post_meta_keys', function (array $keys, int $post_id): array {
    return array_values(array_intersect($keys, [
        'event_date',
        'external_registration_url_link',
    ]));
}, 10, 2);
```

Unlike base fields, a key dropped here is **not** fetched back on demand — the frontend has no way to know it was meant to exist. Drop only keys nothing reads.

`id`, `custom_meta`, `meta_keys_loaded` and `fields_loaded` are structural and are always present. `lpb_popup_fields` still adjusts which base fields a *popup* is considered to bind, which now only reaches `lpb_preload_fields` as context.

### Cache refresh after deploying 1.9.0

The payload is part of the cached HTML, so an upgrade does not reach pages already in a full-page cache. After deploying:

1. **Purge the full-page cache.** Until you do, cached pages keep serving the old, narrower payload. Nothing breaks — a pre-1.9.0 entry has no `fields_loaded`, so the frontend falls back to judging it on which fields are present — but `custom_meta` stays as narrow as the popup bindings made it, which is the behaviour you upgraded to get rid of.
2. **No action needed for the popup scan.** Its transient (`lpb_popup_meta_keys`) is stamped with the plugin version, so 1.9.0 re-scans on its own.
3. **Clear Elementor's element cache** if it is on (Elementor → Tools → Regenerate CSS & Data, or `Plugin::$instance->files_manager->clear_cache()`), since trigger markup is rendered through it.

Ordinary post-save purging covers everything after that — most caching plugins do it by default.

---

## The `lpb:item-selected` Event

Dispatched on `document`, bubbling, once per click:

```js
document.addEventListener('lpb:item-selected', function (event) {
    var postId  = event.detail.postId;
    var popupId = event.detail.popupId;
    var post    = event.detail.post;   // the same object as LoopPopupBridge.posts[postId]

    console.log(post.title, post.custom_meta);
    console.log(post.categories);          // e.g. ["News", "Events"]
});
```

`post.categories` is always an array of category names (HTML-escaped, like every other string in the payload). It is `[]` when the post has no categories or its post type does not use the `category` taxonomy.

It fires roughly two animation frames after the click, **before the popup opens**, with the payload already complete. Two frames because the click animation is allowed to paint first — a slow listener slows the event, never the animation.

### `post.custom_meta` carries every field the post has

Not the fields the popup binds. A listener can read a field no popup displays, and **no hidden widget is needed to make a value available**:

```js
document.addEventListener('lpb:item-selected', function (event) {
    // Present whether or not any popup binds it.
    var url = event.detail.post.custom_meta.external_registration_url_link || '';

    if (url) {
        window.open(url, '_blank');
    }
});
```

Values keep their PHP types, so the usual JavaScript idioms behave:

| ACF field type | Arrives as |
| --- | --- |
| text, textarea, url, email, date, wysiwyg | string (HTML-safe; wysiwyg markup preserved) |
| number, range | number — a `0` is a number, not `""` |
| true/false | boolean — an unchecked box is `false`, not `""` |
| select, checkbox, repeater, flexible content, group, google map, image/file array | array or object, nested as ACF returns it |
| post object, relationship | `{ id, title, permalink }`, or a list of them |
| taxonomy (object) | `{ id, name, slug, taxonomy, permalink }` |
| user | `{ id, display_name }` — public identity only, never the address |

A field with no value is **present and empty**, not missing, so `custom_meta.some_field` is safe to read without guarding. A post whose type has no ACF fields gets `custom_meta: {}`.

Repeater and flexible-content **sub-fields** live inside their parent's value (`post.custom_meta.agenda[0].topic`), not as top-level keys.

> **Changed behaviour.** This event used to fire *after* the popup had opened and been filled, because before the popup existed its meta keys were unknowable and the payload would have been incomplete. It now fires from the click instead.
>
> - A listener that only reads `event.detail` needs no change, and gets its data sooner.
> - **A listener that reaches into the popup DOM must move to `elementor/popup/show`** — there is nothing to read when this fires.

Exactly one event is dispatched **per click**. Note the shift: when the event fired after popup-open, two rapid clicks on different items produced a single event for the item that won. Announcing at click time cannot coalesce that way — doing so would mean waiting to find out whether a later click is coming, which is the wait that was removed. So two rapid clicks now yield two events. If your listener counts selections, de-duplicate on `postId`.

What is still guaranteed: each event carries only its own item's data, and only the last click owns the active context, so only that popup is filled.

---

## Plugin Architecture

```
loop-popup-bridge-for-elementor/
├── loop-popup-bridge-for-elementor.php   Main plugin file, constants, autoloader bootstrap
├── src/
│   ├── Autoloader.php                    PSR-4 autoloader (LoopPopupBridge\ → src/)
│   ├── Plugin.php                        Singleton composition root; boots all components
│   ├── DependencyChecker.php             Checks for Elementor / Elementor Pro; surfaces admin notices
│   ├── Controls/
│   │   └── WidgetControlsManager.php     Injects Loop Popup Bridge controls into legacy and atomic widgets
│   ├── Frontend/
│   │   └── FrontendManager.php           Writes data-lpb-* attributes at render time; enqueues JS;
│   │                                     renders the inline preload payload in the footer
│   ├── DynamicTags/
│   │   ├── DynamicTagsManager.php        Registers all four dynamic tags with Elementor Pro
│   │   ├── ClickedPostFieldTag.php       Inline HTML span placeholder for text/HTML fields
│   │   ├── ClickedPostUrlTag.php         Hash-marker placeholder for link URL fields
│   │   ├── ClickedPostImageTag.php       Query-arg marker for image source fields; ACF image fields only
│   │   └── ClickedPostFormValueTag.php   Plain-text lpb-bind: marker for Elementor Form hidden inputs
│   ├── REST/
│   │   └── PostEndpoint.php              GET /wp-json/loop-popup-bridge/v1/post/{id}
│   ├── Support/
│   │   ├── AtomicTextBindings.php        Carries Clicked Post Field spans through atomic widgets' HTML sanitiser
│   │   ├── FieldRegistry.php             Shared field options, ACF discovery, binding helpers, meta allowlist,
│   │   │                                 and the per-post key set that makes the payload complete
│   │   ├── PopupBindingScanner.php       Resolves a popup's bound meta keys from its saved Elementor data
│   │   └── PostPayload.php               Access checks + the sanitised payload, shared by inline and REST
│   └── Updates/
│       └── GitHubUpdater.php             GitHub release checks and update package handling
├── assets/
│   └── js/
│       └── loop-popup-bridge.js          Click handler, REST fetch with cache, popup open, field fill
├── tests/                                Regression suite; no database or running site required
│   ├── bootstrap.php                     WordPress + ACF doubles
│   ├── run-tests.php                     PHP: payload shape, types, allowlist, access checks
│   ├── dom-shim.js                       Minimal DOM for running the bundle under Node
│   └── run-js-tests.js                   JS: what lpb:item-selected carries, and when
└── stubs/                                PHP stubs for Elementor classes (development only)
```

### Running the tests

```bash
php tests/run-tests.php      # 34 cases
node tests/run-js-tests.js   #  9 cases
```

Neither needs a database, a running WordPress, or a network. The PHP suite stands up small WordPress and ACF doubles; the JS suite runs the real `loop-popup-bridge.js` inside a minimal DOM and drives it with clicks.

---

## Controls Reference

### Advanced Tab → Loop Popup Bridge

| Control | Type | Description |
|---|---|---|
| **Enable Loop Popup Trigger** | Toggle | Marks this widget as a click trigger |
| **Popup** | Select (searchable) | The Elementor Pro popup to open on click |

There is no preload control. Post data is preloaded for every trigger, always. The old **Preload Post Data** toggle was not a real choice: switched off, the first click paid for a round-trip; switched on, the preload could not discover the popup's meta keys, so it fetched an empty `custom_meta` either way. Resolving the keys server-side removed the reason for the setting.

---

## REST Endpoint

```
GET /wp-json/loop-popup-bridge/v1/post/{id}
```

Most page loads never touch this route — the payload is rendered inline. It serves triggers added after render (infinite scroll and other AJAX).

- **Authentication:** None required. This is a public read-only endpoint for publicly available content.
- **Access checks:** The post must exist, have `publish` status, not be password-protected, and belong to a public post type.
- **Custom meta:** The response always carries every custom field the post has — every ACF field that belongs to it, plus anything opted in through `lpb_allowed_meta_keys`. `?meta_keys=key1,key2` only *widens* that set; it is not how a post's own fields arrive, and every key in it is still subject to the allowlist. Raw post meta is never enumerated, so internal WordPress and plugin keys cannot be read through this route.
- **Base fields:** Always all of them, `content` included, so a REST response can serve as the frontend's fallback for anything a trimmed inline payload left out.
- **Popup resolution:** `?popup_id=123` adds whatever meta keys that popup binds, resolved from its saved Elementor data. Since the post's own fields are already included, what this still buys is the keys the post *cannot* answer for — an ACF field from another post type, a key nobody allowlisted — which come back resolved and empty so the binding renders its fallback. Only an `elementor_library` post whose template type is `popup` is accepted; anything else resolves to no keys.
- **ACF fields:** Registered ACF fields are automatically included in the allowlist so popup bindings work without extra configuration.
- **Manual meta keys:** Non-ACF keys must be added through the `lpb_allowed_meta_keys` filter.

**Example response** for `?popup_id=123`:

```json
{
  "id": 42,
  "title": "Example Post",
  "excerpt": "A short excerpt…",
  "content": "<p>Full post content…</p>",
  "permalink": "https://example.com/example-post/",
  "date": "2025-01-15",
  "modified": "2025-03-22",
  "post_type": "post",
  "featured_image": "https://example.com/wp-content/uploads/hero.jpg",
  "featured_image_alt": "Hero image alt text",
  "categories": ["News", "Events"],
  "custom_meta": {
    "event_date": "2025-06-01",
    "external_registration_url_link": "https://tickets.example.com/evt/42",
    "seats_remaining": 0,
    "is_virtual": false,
    "agenda": [
      { "start_time": "18:00", "topic": "Doors open" }
    ]
  },
  "meta_keys_loaded": [
    "event_date", "external_registration_url_link",
    "seats_remaining", "is_virtual", "agenda"
  ],
  "fields_loaded": [
    "title", "excerpt", "content", "permalink", "featured_image",
    "featured_image_alt", "post_type", "date", "modified", "categories"
  ],
  "popup_meta_keys": ["event_date"]
}
```

Note that `custom_meta` holds `external_registration_url_link`, `seats_remaining`, `is_virtual` and `agenda` even though the popup binds only `event_date`.

- `meta_keys_loaded` — every key this response resolved: the post's own fields plus anything the caller asked for, **before** the allowlist. A key listed here with no entry in `custom_meta` was asked for and came back empty, which is different from never having been asked: the frontend renders the binding's configured fallback rather than waiting for data that will never arrive.
- `fields_loaded` — the base fields this payload actually built. Always the full list from REST; an inline payload trimmed with `lpb_preload_fields` reports less, which is how the frontend knows to fetch before announcing the selection.
- `popup_meta_keys` — present only when `popup_id` was passed. Just that popup's own bindings, which is narrower than `meta_keys_loaded`.

**Exposing manual custom meta fields:**

```php
add_filter('lpb_allowed_meta_keys', function (array $keys): array {
    $keys[] = 'event_date';
    $keys[] = 'speaker_name';
    return $keys;
});
```

**Treat every ACF field on a public post as public.** Registered ACF fields are automatically allowlisted, and since 1.9.0 they are returned whether or not anything asks for them — so a visitor who can reach the endpoint receives every ACF field of a published post without needing to know any field key. Do not store internal notes, costs, contact details or anything else non-public in ACF fields on a public post type. Where such a field already exists, drop it with `lpb_post_meta_keys`:

```php
add_filter('lpb_post_meta_keys', fn(array $keys, int $post_id): array
    => array_values(array_diff($keys, ['internal_notes', 'commission_rate'])), 10, 2);
```

---

## Email and Phone URLs

When a **Clicked Post URL** binding points at a field that holds an email address or a telephone number, the frontend prepends the matching URI scheme so the link works as a link:

| Field type | Value | Rendered `href` |
| --- | --- | --- |
| ACF `email` | `test@example.com` | `mailto:test@example.com` |
| Phone add-on (`phone_number`, `phone`, `tel`, `telephone`) | `+1 555 123 4567` | `tel:+1 555 123 4567` |

Notes:

- The classification comes from the **registered field type only** — never from the field label, the meta key, or the shape of the stored value.
- Values that already carry a scheme (`mailto:`, `tel:`, `https:`, …) are left alone, so nothing is double-prefixed.
- The number itself is never rewritten: `+`, spaces, parentheses, hyphens, and extensions are preserved exactly as entered.
- Only the URL binding is affected. The same field used through **Clicked Post Field** or as an Elementor form value still yields the original, unprefixed value, as does the REST response.

Core ACF ships no phone field. If you store phone numbers in a plain Text or Number field — or use an add-on with a different type identifier — opt the field in explicitly:

```php
add_filter('lpb_url_binding_value_type', function (string $type, string $meta_key, ?array $field_data, array $binding): string {
    if ('office_phone' === $meta_key) {
        return 'phone'; // or 'email'
    }
    return $type;
}, 10, 4);
```

Only `'email'`, `'phone'`, and `''` (ordinary URL) are accepted; anything else is discarded, and the existing URL protocol allowlist still decides whether the final link is rendered.

---

## Preloading

Preloading is unconditional and has no setting — the **Preload Post Data** toggle described by older versions of this file no longer exists (see [Controls Reference](#advanced-tab--loop-popup-bridge)).

- **Triggers the page rendered** have their complete payload printed into the footer by PHP, so the first click costs no network request at all.
- **Triggers added afterwards** — Loop Grid infinite scroll, any other AJAX — are picked up by a `MutationObserver` and preloaded from the REST endpoint as they appear. If a visitor clicks one before its request lands, the click joins that request and the event fires when it resolves; the popup opens after, so it never shows a flash of fallbacks.

Either way `lpb:item-selected` fires with a complete payload or not at all.

---

## Elementor Atomic Widget Support

Elementor's newer atomic widgets (widget types prefixed with `e-`, such as `e-image`, `e-heading`, and `e-button`) use a different rendering and settings architecture than legacy widgets. The plugin handles both transparently:

- **Editor:** LPB controls are injected into atomic widgets via the `elementor/atomic-widgets/controls` filter. Props are registered in the widget schema via `elementor/atomic-widgets/props-schema` so settings are preserved when saved.
- **Frontend:** Because atomic widgets render via Twig templates (no `<div _wrapper>`), the plugin uses PHP output buffering to wrap the rendered output in a `<div data-lpb-trigger="1" …>`. The JavaScript click handler finds this wrapper with `closest()` regardless of which inner element was clicked.

### Dynamic tags in atomic widgets

Legacy widgets store a dynamic tag as a shortcode-like string under `settings.__dynamic__`. Atomic widgets store it as a typed prop value that *replaces* the prop it is bound to, at whatever depth that prop lives. An Atomic Image bound to **Clicked Post Image** saves as:

```json
{
  "settings": {
    "image": {
      "$$type": "image",
      "value": {
        "src": {
          "$$type": "dynamic",
          "value": {
            "name": "lpb-clicked-post-image",
            "group": "loop-popup-bridge",
            "settings": { "field": { "$$type": "string", "value": "meta:event_image" } }
          }
        },
        "size": { "$$type": "string", "value": "full" }
      }
    }
  }
}
```

`PopupBindingScanner` reads both shapes. The atomic walk matches on the shape of the node — `$$type: "dynamic"` naming one of the plugin's own tags — rather than on a fixed path, so a tag bound to any prop of any atomic widget is discovered, and both shapes resolve through the same `FieldRegistry::resolve_selection()` the tag itself calls at render time.

Two consequences of Elementor's atomic pipeline the plugin has to accommodate:

- **The fallback image arrives under a different key.** Elementor resolves a dynamic tag's `MEDIA` control through `Image_Prop_Type` before the tag is constructed, so the tag receives `src`, not `url`. Elementor also merges the control's default over every media value, so `url` is always present and always holds the placeholder — which is why `src` is read first. Legacy media values carry no `src` key and are unaffected.
- **The rendered `src` is escaped twice.** `atomic-image.html.twig` pipes the URL through `e('full_url')` (`esc_url`, which turns `&` into `&#038;`) and Twig's HTML autoescaping then escapes that entity's own `&`. The browser hands `getAttribute('src')` back as `?lpb-field=meta&#038;lpb-meta-key=…`, so the frontend normalises entity-encoded `&` separators before reading a marker. The legacy Image widget, and `href` markers in both architectures, are unaffected.

### Clicked Post Field in atomic text widgets

**Clicked Post Field** works in an Atomic Heading, Paragraph or Button the same way it does in their classic counterparts: the final HTML carries the same `<span data-lpb-field=…>` placeholder, so the frontend fills it with no special handling.

Getting that span through Elementor takes one extra step. The heading title, paragraph text and button text are `Html_Prop_Type` props, and Elementor's `Render_Props_Resolver` passes every string such a prop resolves to through `Html_Prop_Type::sanitize_allowed_html()`. That is a `wp_kses()` call whose allowlist keeps no attributes on `<span>`, and it runs right after the dynamic tag renders. Without intervention the span reaches the template as a bare `<span>Fallback</span>`. The allowlist is passed to `wp_kses()` as an array, so the `wp_kses_allowed_html` filter never sees it and there is no supported way to widen it.

So the plugin lets Elementor sanitise an inert token instead:

1. On `elementor/frontend/before_render` (priority 9), `FrontendManager` checks each atomic widget's raw settings for a `lpb-clicked-post-field` dynamic prop at any depth (`PopupBindingScanner::contains_tag()`). For a bound widget it opens an output buffer and an `AtomicTextBindings` capture.
2. While a capture is open, `ClickedPostFieldTag` registers its span and renders a token (`lpbtok` plus 16 hex digits) instead. Letters and digits pass through kses, entity normalisation and every Twig escaper untouched, and Elementor still wraps the token with the tag's **Before**/**After** text, so a paragraph renders `Presented By: lpbtok…`.
3. On `elementor/frontend/widget/after_render` (priority 11), the buffer is closed and each token is swapped back according to where it landed: the span in text, the attribute-escaped fallback inside a tag (a tag bound to a link or placeholder prop), and the HTML-escaped fallback inside `<textarea>`, `<title>`, `<script>` or `<style>`.

The capture opens at 9 and closes at 11, around the trigger capture's 10, so a widget that is both a trigger and a bound field (such as a clickable heading) nests both buffers correctly and still ends up inside its `data-lpb-trigger` wrapper.

Tokens only exist while a capture is open, so none can reach the classic widget path, REST responses, the editor canvas or markdown rendering. Outside a capture the tag renders its span exactly as before, byte for byte.

### Atomic Form fields

**Clicked Post Field (Form Text)** works in an Atomic Form, but the marker cannot arrive the way it does in a legacy form, because the atomic field widgets expose different props:

| Widget | Marker transport | What is populated |
|---|---|---|
| **Input** | `placeholder` — the widget has no value or default-value prop | the live `.value` |
| **Text area** | `placeholder` — likewise, and the element body stays empty | the live `.value` |
| **Checkbox** | the **Choice value** prop's real `value` attribute | the submitted `.value`; the checked state is never touched |
| **Radio button** | the **Choice value** prop's real `value` attribute | the submitted `.value`; the checked state is never touched |

The frontend copies whichever marker it finds into `data-lpb-form-value-marker` on first read, and every later pass reads it from there. That is what makes the binding survive: a placeholder has to be cleared once captured, both because a visitor would otherwise read the raw marker as help text and because Elementor's submit handler falls back to the placeholder for a field's label; and setting `.value` on a radio or checkbox writes through to its `value` attribute, destroying the marker in place. `data-lpb-marker` is deliberately not reused — that attribute already carries the select/radio choice marker.

A marker is only ever read from a placeholder when the field sits inside an Atomic Form — an ancestor `form[data-element_type="e-form"]` (or `data-e-type`) *and* the `data-interaction-id` Elementor's own submit handler keys on — and only when the text begins exactly with `lpb-bind:`. An ordinary placeholder is left alone.

Elementor's atomic Checkbox and Radio templates build `value` with `e('html_attr')` and then print it without `| raw`, so Twig's HTML autoescaping escapes the escaper's own output and the marker's `:` and `|` reach the browser still entity-encoded. One entity layer is decoded before the marker is read. The Input and Text area placeholder is printed *with* `| raw`, arrives one layer shallower, and needs nothing.

Hydrated values reach the server unchanged: Elementor's atomic submit handler reads each field's `.value` off the live DOM when the form is sent, so no synthetic `input`/`change` event is dispatched.

Two limitations follow from the prop schemas rather than from the plugin:

- An Atomic Input or Text area bound to Form Text cannot also show placeholder text, because the placeholder *is* the transport.
- **Clicked Post Field (Form Select)** and **(Form Radio)** still only generate choices for legacy Elementor form widgets. The atomic Select renders its options from a static `options` prop rather than from per-option dynamic tags, and an atomic Radio button is a standalone widget with no `.elementor-field-subgroup` wrapper to append generated items to, so neither has a place for the `lpb-bind-select:` / `lpb-bind-radio:` markers those tags emit. Bind an atomic Checkbox or Radio's **Choice value** with Form Text instead when a single value is enough.

---

## Updates

The plugin includes a GitHub-based updater. WordPress checks the latest published GitHub release, caches the response for 12 hours, and shows the normal plugin update UI when a newer release is available.

The Plugins screen also adds a **Check for updates** row action. That action is nonce-protected and requires the `update_plugins` capability.

---

## Changelog

### 1.9.0

**The `lpb:item-selected` payload is now complete, and popup bindings no longer decide what it contains.**

- `event.detail.post.custom_meta` carries **every ACF field that belongs to the clicked post**, whether or not any popup binds it. Reading a field the popup does not display no longer requires a hidden widget bound to it:

  ```js
  // Works with no popup binding and no hidden widget.
  e.detail.post.custom_meta.external_registration_url_link
  ```

- The payload also carries **every base field, `content` included**. It used to be inlined only when a popup bound the Content field.
- The key set is resolved from the post, not from a popup: ACF field groups whose location rules match the post (saved or not — an unsaved field is present and empty), plus anything ACF has a value stored for, plus keys opted in through `lpb_allowed_meta_keys`. Raw post meta is still never enumerated, so internal WordPress and plugin keys stay out.
- Repeater and flexible-content **sub-fields** are reachable through their parent's value and are no longer candidates for top-level `custom_meta` keys.
- **Complex field types no longer serialise to `""`.** A `WP_Term` (taxonomy field returning objects) now arrives as `{id, name, slug, taxonomy, permalink}` and a `WP_User` (user field) as `{id, display_name}` — public identity only, never the address. `stdClass` and `JsonSerializable` values are unwrapped and sanitised like arrays. Post objects keep their existing `{id, title, permalink}` shape, scalars keep their types (`0` stays a number, `false` stays a boolean), and nesting is preserved to a depth of 16.
- Works identically through inline preloading and the REST/AJAX path — both go through `PostPayload::build()`, so a trigger added by infinite scroll gets the same payload as one the page rendered.
- Inline triggers still take **no network request** on click.

**New in the payload**

- `fields_loaded` — the base fields an entry actually built. The frontend compares it against `window.LoopPopupBridge.baseFields` and, if an entry is short (only possible when a site trims with `lpb_preload_fields`), fetches the complete payload from REST **before** dispatching `lpb:item-selected`. A listener never receives a partial object.
- `meta_keys_loaded` now reports the post's own keys as well as the ones the caller asked for.

**New filters**

- `lpb_post_meta_keys` (`array $keys, int $post_id`) — the complete custom field key set for a post. The lever for page weight, and the way to keep a sensitive field out of a public payload. A key dropped here is not fetched back on demand.
- `lpb_preload_fields` now receives a third argument: the base fields the page's popups bind, as context. Existing two-argument callbacks are unaffected.

**Page weight and upgrading**

- Always inlining `content` costs roughly 20 ms and 174 KB per entry on Elementor-built posts. Trim it with `lpb_preload_fields` where that trade is wrong; the frontend fetches it on demand, so trimming stays a performance choice and never a correctness one. See [Page weight](#page-weight).
- **Purge your full-page cache after deploying.** Cached pages keep serving the old, narrower payload until you do. The popup scanner's transient re-scans on its own (it is version-stamped). See [Cache refresh after deploying 1.9.0](#cache-refresh-after-deploying-190).
- **Review your ACF fields on public post types.** Every one of them is now returned for published posts without being asked for.

**Other**

- Added a regression suite that runs with no database, site or network: `php tests/run-tests.php` and `node tests/run-js-tests.js`.
- `FieldRegistry::get_post_meta_keys()` and `FieldRegistry::is_acf_field()` are new public helpers.

### 1.8.1
- Fixed **Clicked Post Field** not populating in Elementor atomic text widgets (Atomic Heading, Paragraph and Button text). Elementor's atomic HTML sanitiser (`Html_Prop_Type::sanitize_allowed_html()`) strips every attribute from the tag's `<span>`, so the binding rendered as a bare `<span>Fallback</span>` the frontend never found. While a bound atomic widget renders, the tag now emits an inert token that survives sanitisation, and the plugin swaps the real span back in once the widget has rendered. **Before**/**After** text is kept, so `Presented By: <span data-lpb-field="meta" …>` renders in full.
- A token that lands inside a tag (the field bound to an attribute-style prop) or inside `<textarea>`, `<title>`, `<script>` or `<style>` is replaced with the escaped fallback text, so the markup cannot break.
- Classic widgets, REST responses, the editor and markdown rendering are unchanged: tokens only exist while a bound atomic widget's output is being buffered. No JavaScript changes.
- Added `PopupBindingScanner::contains_tag()` and `ClickedPostFieldTag::NAME`.
- Updated Elementor compatibility metadata through Elementor 4.3.5 and Elementor Pro 4.3.2.

### 1.8.0
- The post payload now includes `categories`: an array of the names of the categories assigned to the post. It reaches `lpb:item-selected` listeners as `event.detail.post.categories`, and the REST endpoint returns it too, so items inserted later by infinite scroll or other AJAX carry it as well.
- `categories` is always an array: `[]` when the post has no categories or its post type does not use the `category` taxonomy. Names are HTML-escaped like every other string in the payload, so a category named "News & Events" arrives as `News &amp; Events`.
- `categories` is a cheap field, so it is always preloaded and never gated the way `content` is. It adds a few bytes per entry.

### 1.7.3
- **Clicked Post Field (Form Text)** now populates Elementor **Atomic Form** fields. Elementor's Atomic Input and Text area have no value or default-value prop, so their only dynamic-tag-capable text setting is the placeholder — the marker rendered as `placeholder="lpb-bind:…"`, which the frontend never read, and the field was skipped. Atomic Input and Text area now populate their live `.value` from the placeholder-borne marker.
- Atomic **Checkbox** and **Radio button** now populate their submitted value when Form Text is attached to the **Choice value** prop. Only `.value` is written — the checked state is left exactly as the visitor or the widget set it. Elementor's atomic templates print that attribute double-escaped, so the marker's own `:` and `|` arrive entity-encoded; one entity layer is decoded before the marker is read.
- An atomic marker is preserved in `data-lpb-form-value-marker` the first time it is read, and the raw marker is cleared off the placeholder in the same step, so it is never shown to a visitor and never submitted as the field's label. The same popup can be opened for one post after another and each atomic field takes the new value, because the binding no longer lives in an attribute the fill overwrites.
- Scalar form bindings now answer to the same "unknown is not empty" guard as every other binding, for base fields as well as custom meta, and are visible to the missing-field refetch — so a narrower payload can no longer blank a field a complete one already filled.
- Legacy Elementor v3 form fields are unchanged: the HTML `value` attribute and a textarea's default content are still read first, radio and checkbox groups are still reached only through the existing `lpb-bind-radio:` choice path, and **Form Select** / **Form Radio** are untouched.

### 1.7.2
- Fixed **Clicked Post Image** not populating in an Atomic Image. Elementor's atomic image template escapes the rendered `src` twice, so the binding marker reached the browser as `?lpb-field=meta&#038;lpb-meta-key=…` and everything after the first separator was invisible to the marker parser — the image resolved with no meta key and kept its placeholder. The frontend now normalises entity-encoded `&` separators when reading a marker.
- `PopupBindingScanner` now discovers dynamic tags saved as atomic typed prop values (`$$type: "dynamic"`), at any depth in a widget's settings, so atomic bindings are preloaded rather than fetched on the popup's first open. Legacy `__dynamic__` scanning is unchanged.
- The scanner's cache stamp carries a scan-schema salt, so results cached before this release are re-scanned without clearing unrelated transients.
- **Clicked Post Image** now honours a fallback image chosen on an atomic image, which previously fell through to Elementor's placeholder.
- Updated Elementor compatibility metadata through Elementor 4.2.3 and Elementor Pro 4.2.3.

### 1.0.4
- Added GitHub release update checks and a manual "Check for updates" plugin row action.
- Added folder normalization after GitHub archive installs so updates keep the canonical plugin directory name.
- Updated Elementor compatibility metadata through Elementor 4.0.1 and Elementor Pro 4.0.1.

### 1.0.3
- Improved dynamic tag field handling with shared field registry helpers.
- Added automatic ACF field discovery for text, URL, and image-capable bindings.
- Added server-side custom meta allowlisting for manually entered keys.

### 1.0.2
- Added popup-side dynamic tags for URL, image, and Elementor Form hidden-value bindings.
- Improved frontend field hydration, custom meta fetching, and client-side caching.

### 1.0.1
- Added support for Elementor atomic widgets (e-image, e-heading, e-button, etc.) in both the editor panel and the frontend trigger system.

### 1.0.0
- Initial release.
- Loop Popup Bridge controls in every widget's Advanced tab.
- Four dynamic tags: Clicked Post Field, Clicked Post URL, Clicked Post Image, Clicked Post Form Value.
- Public read-only REST endpoint for published posts with opt-in manual custom meta.
- Client-side post-data cache to eliminate repeated network requests.
- Preload option for above-the-fold items.

---

## License

GPL-2.0-or-later — see [https://www.gnu.org/licenses/gpl-2.0.html](https://www.gnu.org/licenses/gpl-2.0.html).
