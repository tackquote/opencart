# TackQuote for OpenCart

> Part of the TackQuote integrations family. All platforms are listed on the TackQuote GitHub organization page: [github.com/tackquote](https://github.com/tackquote) (TackQuote integrations index).

An OpenCart 4.x extension with **two independent halves**:

| Half | Direction | What it is |
|------|-----------|------------|
| **Quote button** | store → TackQuote | A "Request a Quote" button on product pages that posts to `POST /v1/integrations/opencart/quote-requests` on the TackQuote API, authenticated with a **TackQuote API key**. |
| **Catalog / order feed** | TackQuote → store | JSON routes `index.php?route=extension/tack/api/{product.list,order.list,order.priced,order.add}`, authenticated with a **feed token you generate in this store**. This is what `OpenCartService` in the TackQuote API calls to sync products, import orders and place quote-accepted orders. |

The two halves use **different secrets on purpose**. The API key lets this
store talk to TackQuote; the feed token lets TackQuote talk to this store.
Neither is usable in the other direction.

Distribution authority: merchants install the public
[`tack.ocmod.zip`](https://github.com/tackquote/opencart/releases/latest/download/tack.ocmod.zip)
release asset directly. Keep that exact filename. The optional
[`tack-opencart-source.zip`](https://github.com/tackquote/opencart/releases/latest/download/tack-opencart-source.zip)
asset is source-only for review and local builds; do not upload it to OpenCart.

Both links resolve to the newest GitHub release rather than a pinned tag, so they never
go stale when the next version ships. `scripts/package.sh` is what emits both assets, under
exactly these names.

> ## ⚠️ The package MUST be named `tack.ocmod.zip`
>
> OpenCart derives the extension code from the **zip filename** — "a folder will be
> created into the `extension/` directory based on the name of your file"
> ([developer guide](https://docs.opencart.com/developer-guide/extensions)). **Nothing
> inside the package pins it.** `install.json`'s `"code": "tack"` is not one of the
> documented keys and drives nothing.
>
> Every namespace in this extension hard-codes `…\Extension\Tack\…`, and the event
> actions registered at install time are `extension/tack/event/quote.productPage` and
> `…quote.footer`. So a zip named anything else — `tackquote.ocmod.zip`,
> `tack-opencart-source.zip`, `tack.ocmod (1).zip` from a browser re-download — **installs
> cleanly, reports success, and then 404s on every single route**: no quote button, no
> settings screen, no catalog feed, and nothing in the error log pointing at the cause.
>
> The packaging check in `tests/run.php` reads the required code out of the admin
> controller's own namespace and fails if it no longer matches the shipped
> `tack.ocmod.zip`, so this cannot drift silently. (The monorepo guarded the same
> invariant from `scripts/package-integrations.sh`; that script is not part of this
> repository — `scripts/package.sh` builds the artifacts here.)

> **New in 1.8.1.**
>
> - **A label belongs to its own form.** The quote form of the layout module and the quote list used
>   the same field ids, so a tap on "Email" in one could go to the other. Every form now has its own,
>   and the module works when a page has it twice. If your own styles or scripts use an id such as
>   `#tackquote-open-btn`, use the class of the same name.
> - **Errors a shopper can read.** When TackQuote refuses a request, the shopper reads your store's
>   own sentence with the name of the field to check. What TackQuote wrote is in the error log.
> - **A reused order number is told apart.** When the order of a quote was deleted and your database
>   gave its number to another order within ten minutes, that order was taken for the quote's.

> **New in 1.8.0 (2027-01-02).**
>
> - **Orders at the agreed prices.** An accepted quote that TackQuote turns into an order here has
>   the prices, options, discount, shipping and tax the buyer accepted, and is placed once.
> - **The order email says how the quote is paid.** OpenCart's email told the buyer that the order
>   waits for a payment to be confirmed. For an order from an accepted quote it now says that payment
>   is as agreed on the quote. All other order emails stay as they are.
> - **The quote buttons ask for what the shopper chose.** On a product with options, the chosen
>   options are in the name of the quote line, at the price your cart would charge for them. Before,
>   the quote had the product's own name and base price. If a required option is not chosen, the
>   shopper is told which. The quote button on a category page opens the product first, as your
>   store's own Add to Cart does. Of an uploaded file the quote has the name; the file itself is
>   under System > Maintenance > Uploads.
> - **Ticked boxes, texts and dates are placed on the order too.** What cannot be, such as an uploaded
>   file, TackQuote tells you to add.
> - **Is the order paid?** A new setting, *Order statuses that mean the order is paid*, tells TackQuote
>   when to mark the quote of an order paid (see *The feed routes*). It is empty after the update.
> - The quote form of the layout module takes 30 requests from one visitor in ten minutes. After
>   that it asks to wait, and keeps what was filled in.
> - The quote form of the layout module starts with the quantity the shopper set on the product page,
>   and shows only the newest message.
> - Long option names in the grid and in the quote list wrap instead of being cut, on a phone too. Small text in the grid can
>   be read on gray pages. The quote list button no longer covers the grid's message or its buttons,
>   and the message no longer touches the buttons.

> **New in 1.7.1 (2027-01-02).** Messages, order limits and quantity boxes of the size and color
> grid can now be read on gray page backgrounds. White, light and dark pages look as before.
> After an update shoppers get the new scripts and styles at once, not the ones their browser kept.

> **Upgrading: copy your settings first.** OpenCart does not install over an extension that is
> already there ("Extension already installed!"). To upgrade:
>
> 1. Open the TackQuote module and note its settings, such as the button options and your API key.
> 2. Extensions > Extensions > Modules: uninstall TackQuote. This deletes its settings.
> 3. Extensions > Installer: uninstall and delete the old TackQuote package, upload the new
>    `tack.ocmod.zip` and install it.
> 4. Extensions > Extensions > Modules: install TackQuote, enter the settings again (or use
>    Connect with TackQuote) and save.
>
> If Connect with TackQuote created your API key, step 2 also revokes that key, so connect again
> in step 4. A key you created yourself stays valid. Quotes already in TackQuote are not affected.

> **New in 1.7.0 (2027-01-01).** A size and color grid on products with options, off by default:
> shoppers type a quantity for each option and add them all to the cart, or ask for one quote,
> in one step. Visitors see your store's own prices unless you switch that off. It needs a
> TackQuote server that offers the grid; without one the product page stays as it is.

> **New in 1.6.0 (2026-12-24).** The quote form now asks for the company details and the
> questions you require in TackQuote's buyer settings, so a request that needs them is no longer
> refused. If a request still fails, the shopper sees one plain line instead of a technical
> message; only a message that names a field to fix is shown as TackQuote wrote it. If TackQuote
> stops accepting this store's API key, the quote buttons hide until Test connection succeeds
> again. Switching the module on or off, and uninstalling it, tells TackQuote (uninstall also
> revokes a key that Connect with TackQuote created). An older TackQuote simply keeps the form
> as it was. Details: [Registration policy, errors and lifecycle](#registration-policy-errors-and-lifecycle-160).

> **New in 1.5.1 (2026-12-22) — no new features.** The API client no longer calls `curl_close()` on
> PHP 8 (PHP 8.5 deprecates it). OpenCart 4.1.0.4, the current release, needs PHP 8.1 or later.

> **New in 1.5.0 — Connect with TackQuote, no key to copy.** Extensions > Modules > TackQuote
> has a **Connect with TackQuote** button. It sends you to TackQuote to sign in (or create a
> workspace, with no email-confirmation step), you approve, and you land back on this page with
> the extension's API key saved where a pasted key goes and tested. The key carries
> `quotes:write`, and since the size and color grid `storefront:read` too; it is named `OpenCart extension (Connect) - <store host>` in TackQuote under
> Settings > Developer > API Keys, and counts as one of your TackQuote plan's storefronts, all
> stores and plugins together (the Free plan includes one, so it works on Free while it is your
> only connected store). Pressing Connect again for the same store replaces its key. Pasting a
> key keeps working exactly as before. **Disconnect** removes the key here and, when Connect
> issued it, revokes it in TackQuote (`POST /integrations/opencart/plugin-key/revoke`, used only
> when the ping lists `plugin_key_revoke`); it is refused while quote-only mode is on.
>
> How it is kept safe: the store must be https (plain http only on a local development host);
> a PKCE S256 verifier and a random `state` stay in **your admin session** (only the state's
> SHA-256 is kept) and are used once; the browser is sent only to TackQuote's OpenCart consent
> page for the request TackQuote just opened (`Connect::consentHost()`); the one-time code is
> exchanged server to server and is useless without the verifier. TackQuote sends the browser
> back to a small static page this extension ships,
> `extension/tack/catalog/view/connect/return.html`, which forwards to the admin callback from
> your store's own address. That hop exists because OpenCart 4.1 sets its session cookie
> `SameSite=Strict` and shares it between admin and storefront: arriving at the admin straight
> from tackquote.com would show the login page and log you out. The page reads only the admin
> folder name and your admin `user_token` from its address, checks their shape, and builds the
> admin URL from its own location and origin (a path containing `//` is refused, here and by
> TackQuote). Keep the session SameSite setting (`config_session_samesite`, System > Settings)
> at its default `Strict`: Connect is built for it and needs no change. Your admin `user_token`
> travels in the connect return URL (it is OpenCart's per-session admin token, the same value in
> every admin link, and opens nothing without your session cookie); TackQuote keeps it only in
> the 15-minute connect request. Needs your admin to be one folder directly under your store
> address (the default `admin/` or a renamed one) on the same host; otherwise paste a key.
> Needs TackQuote with `/v1/storefront-connect/opencart` (an older server answers 404 and the
> button says to paste a key).

> **New in 1.4.0 — your TackQuote forms on your pages.** A new module, **TackQuote form**
> (Extensions > Modules; one instance per form, placed with Design > Layouts at any
> position), shows one of your TackQuote General forms (built in TackQuote under Forms) by
> framing its hosted page from the TackQuote website, which runs the form, its spam check and
> its limits, and receives the submission. Nothing a visitor types reaches OpenCart and no
> route is added for it. The form picker reads `GET /integrations/opencart/general-forms`
> in the admin only, kept five minutes in
> OpenCart's cache; a save stores the link that list gave, never a posted one. The storefront
> never asks TackQuote: it checks the saved link again on every render (https, the website
> host that belongs to the API URL — `api.tackquote.com` gives `tackquote.com`, an API URL
> that is not `api.<host>` allows tackquote.com and its subdomains — `/f/<workspace>/<form>`,
> the query exactly `embed=1`) and renders nothing otherwise. The iframe is sandboxed
> (`allow-scripts allow-forms allow-same-origin allow-popups`), lazy, sends only the origin as
> referrer, and grows with the form through a listener that accepts only its own iframe and
> TackQuote's origin, type `tackquote:form-height`, a finite height clamped to 100 to 10,000 px.
> The multi-instance module contract (`setting/module` `addModule`/`editModule`/`getModule`)
> follows core's HTML Content module, including the hidden `module_id` field that makes a
> second Save edit the instance the first one created.

> **New in 1.3.2 — Test connection no longer reports a wrong API key as connected.**
> The button calls `GET /integrations/opencart/ping`, which TackQuote authenticates
> with the API key. It used to fall back to `GET /health` when the ping failed for any
> reason, and `/health` answers 200 without a key, so a wrong or revoked key read
> "Connected". Now a 401 (TackQuote's answer to a wrong, revoked or expired key) says
> *TackQuote rejected this API key*. A 403 comes with a valid key (for example the
> plan's monthly API-call limit) and shows TackQuote's own message. `/health` is tried
> only when the ping got no answer, a 404 or a 5xx, and it counts only when the body is
> TackQuote's own health answer (`"status": "ok"`, `"database": "connected"`, a numeric
> `uptime`), never a web page or another service's `{"status":"ok"}`. After no answer or
> a 5xx the result is a warning that the API is reachable but the key could not be
> checked, never "Connected". After a 404 the API URL setting is almost always wrong
> (usually missing `/v1`): when TackQuote's `/health` answers at that host the button
> says *TackQuote answered, but not at the API address: check the TackQuote API URL
> setting (it should end in /v1)* instead of asking you to try again. A 2xx counts as connected only when it is the ping's own
> `{"ok": true}`, so a wrong API URL serving a web page is an error. A lapsed TackQuote
> account still answers that, so it reads connected.

> **New in 1.3.1 — documentation only, no code change.** Reconciled against the
> TackQuote monorepo copy of this extension before that copy was retired. The
> distribution contract above was stale: it named `tack-opencart.zip` at `v1.1.0` and
> told merchants to build the installer themselves, when `scripts/package-all.sh` has
> emitted a ready-to-install `tack.ocmod.zip` (plus an optional
> `tack-opencart-source.zip`) since repo tag `v1.2.0`. The Build, Tests and Layout
> sections also pointed at monorepo paths (`scripts/package-integrations.sh`,
> `dist/extensions/`, `integrations/opencart/`) that do not exist in this repository.
> No PHP, Twig or JavaScript changed; the suite is unchanged at 67 checks.

> **New in 1.2.0 — the button is where buyers look for it, and one quote can hold many
> products.** Three changes, matching what the WooCommerce and Magento extensions already do:
>
> 1. **Beside Add to Cart, not under the description.** A `catalog/view/product/product/after`
>    view event injects the controls immediately after core's Add to Cart button
>    (`id="button-cart"`). No theme file is edited and no OCMOD patch is applied. If a theme
>    has renamed that button the event injects nothing and leaves the page untouched — the
>    layout-module placement remains as a fallback.
> 2. **A multi-product quote list.** "Add to Quote" collects products — from product pages and
>    from category/search tiles — into a list held in `localStorage`, shown in a floating
>    launcher and a three-step panel (items → your details → done). The list **never touches
>    the OpenCart cart**: quoting is not buying, and a buyer pricing twelve items must not have
>    their cart, shipping estimate or abandoned-cart email disturbed.
> 3. **Prices come from the catalog, never the browser.** The panel posts only product ids and
>    quantities; `Tackquotes::quoteList()` re-reads every name, model and price server-side. A
>    request forging `unitPrice=0.01`, a SKU and a product name was stored at the real
>    2000.00 with the real SKU.
>
> Also in 1.2.0: a session-scoped submission throttle (5 per 10 minutes — the sixth request is
> refused), a 50-line cap per quote, and four new settings covering the labels and each
> placement.

> **Fixed in 1.1.1 — the storefront button could not be placed at all.** The settings
> group was `module_tackquote_*` while the module code is `tackquotes`. OpenCart's
> Design > Layouts form lists a single-instance module only when a setting named
> `module_<code>_status` exists (`admin/controller/design/layout.php:262`), so TackQuote
> was missing from every layout position picker. Nothing in the admin hinted at it: the
> extension installed, the module installed, the settings screen saved successfully and
> `Status = Enabled` persisted. Only the storefront half was affected; the catalog/order
> feed routes were reachable throughout. Found by installing the extension into a real
> OpenCart 4.1.0.4 store rather than by reading the code.
>
> If you installed 1.1.0, re-save the settings screen after upgrading — the old
> `module_tackquote_*` rows are ignored, and 1.1.1 writes the correctly named ones.

> **New in 1.1.0.** The feed half did not exist before. `OpenCartService` had
> always called `extension/tack/api/*`, but TackQuote published nothing that
> answered there, so every catalog/order sync 404'd and the docs told merchants
> to write the endpoints themselves. They now ship here.
>
> 1.1.0 also **relaid out the package**. See "Layout" below — the 1.0.0 tree
> could not be installed by either supported method.

## Layout

```
./                                                (repository root)
├── install.json
├── README.md
├── admin/
│   ├── controller/module/tackquotes.php          settings screen + Test connection
│   ├── controller/module/tackquote_form.php      1.4.0: "TackQuote form" module instances
│   ├── language/en-gb/module/tackquotes.php
│   └── view/template/module/tackquotes.twig
├── catalog/
│   ├── controller/module/tackquotes.php          storefront button + quote AJAX
│   ├── controller/option_grid.php                the size and color grid's requests (1.7.0)
│   ├── controller/quotemode.php                  quote-only mode ENFORCEMENT + blocked page
│   ├── controller/event/quote.php                product-page / footer view events
│   ├── controller/api/product.php                GET  …route=extension/tack/api/product.list
│   ├── controller/api/order.php                  GET  …route=extension/tack/api/order.list
│   │                                             POST …route=extension/tack/api/order.add
│   ├── language/en-gb/module/tackquotes.php
│   ├── language/en-gb/module/option_grid.php     the grid's words, to translate
│   ├── view/javascript/tack/option-grid.js       hands the grid this store's data
│   ├── view/javascript/tack/shared/option-grid.js  TackQuote's own grid file, do not edit
│   └── view/template/
│       ├── module/tackquotes.twig
│       └── quote/{controls,drawer,blocked,option_grid}.twig
└── system/library/
    ├── api_client.php                            store → TackQuote HTTP client
    ├── api_guard.php                             TackQuote → store auth/paging/JSON
    ├── agreed_order.php                          orders at the prices of an accepted quote
    ├── chosen_options.php                        keeps chosen boxes, texts and files for the order
    ├── order_ledger.php                          which order was placed for which quote
    ├── option_grid.php                           the grid: options, prices, stock, cart
    └── quote_only.php                            who is quote-only, in one place
```

This is OpenCart 4's real extension layout, confirmed against **OpenCart's own
developer guide** — <https://docs.opencart.com/developer-guide/extensions> — and
cross-checked against the 4.0.2.3 source rather than assumed:

- The Extension Installer extracts the **zip root** into `extension/<code>/`,
  with no `upload/` folder stripping and no `extension/<code>/` prefix of its
  own — so the zip must contain `install.json`, `admin/`, `catalog/`, `system/`
  at its root. Core's own bundled extension has exactly this shape
  ([`upload/extension/opencart/`](https://github.com/opencart/opencart/tree/4.0.2.3/upload/extension/opencart)).
  [installer.php](https://github.com/opencart/opencart/blob/4.0.2.3/upload/admin/controller/marketplace/installer.php) ·
  [developer guide](https://github.com/opencart/opencart/blob/master/docs/developer-guide/extensions.md)
- `<code>` comes from the **zip filename** (`basename($filename, '.ocmod.zip')`),
  not from `install.json`. The archive must therefore be named
  **`tack.ocmod.zip`** — that is what makes the routes resolve as
  `extension/tack/api/*`, which is the contract `OpenCartService` calls.
- `catalog/controller/startup/extension.php` registers
  `Opencart\Catalog\Controller\Extension\Tack` → `extension/tack/catalog/controller/`,
  and `system/engine/autoloader.php` maps the rest of the class name to a file
  with `strtolower(preg_replace('~([a-z])([A-Z]|[0-9])~', '\1_\2', …))` — which
  is why the client library is `api_client.php`, not `apiclient.php`.
  [startup/extension.php](https://github.com/opencart/opencart/blob/4.0.2.3/upload/catalog/controller/startup/extension.php) ·
  [autoloader.php](https://github.com/opencart/opencart/blob/4.0.2.3/upload/system/engine/autoloader.php)
- `index.php?route=extension/tack/api/product.list` is split at the **last dot**
  into route `extension/tack/api/product` + method `list`.
  [action.php](https://github.com/opencart/opencart/blob/4.0.2.3/upload/system/engine/action.php)
- An extension's catalog controllers are **not confined to `module/`**. The
  vendor guide's own worked example puts one at `catalog/controller/events.php`
  (namespace `…\Extension\TestModule`, invoked as
  `extension/test_module/events.onCartAddBefore`), which is exactly the shape
  the `api/` directory here uses.
- JSON is emitted the way the vendor guide emits it:
  `$this->response->addHeader('Content-Type: application/json')` +
  `setOutput(json_encode($json))`.

### Two places the vendor guide is not a reliable source

Recorded so a future reader does not "fix" working code to match a doc bug:

- The guide's directory listing says the storefront template lives at
  `catalog/view/theme/default/template/module/…`. **No released OpenCart does
  that.** 4.0.2.3, 4.1.0.3 and master all register
  `DIR_EXTENSION . <code> . '/catalog/view/template/'` in
  `catalog/controller/startup/extension.php`, and core's own bundled extension
  keeps its templates at `extension/opencart/catalog/view/template/module/`.
  This package follows the source.
- Template **extension**: `.twig` on 4.0.x and 4.1.x, `.html` on master
  (1.7.0). This package ships `.twig` and declares 4.0.x/4.1.x
  compatibility accordingly; a future 4.2 will need the storefront/admin twig
  files renamed.

### Not covered by the vendor docs

- **Authenticating a custom extension route.** OpenCart publishes nothing on
  this. Its only API page,
  <https://docs.opencart.com/admin-interface/system/users/api>, documents the
  admin-managed API user for core's *session cart/checkout* API, which an
  extension controller cannot reuse. The Bearer + `hash_equals()` scheme here is
  TackQuote's own, chosen to match what the connector already sends. That page
  does recommend IP-restricting API credentials — worth applying to these routes
  at the web-server level.
- **SQL escaping.** The Coding Standard page
  (<https://docs.opencart.com/developer-guide/coding-standard>) covers naming
  and formatting only; no escaping guidance exists anywhere in the docs, and
  `$this->db` has no prepared-statement API. The `(int)`-cast /
  `$this->db->escape()` idiom used here is taken from core's own models.

**What 1.0.0 got wrong** (recorded so it is not reintroduced): it shipped
`upload/admin/controller/extension/tackquote/module/tackquotes.php` — both an
`upload/` wrapper the installer does not strip *and* a second
`extension/<code>/` segment. Installed through the Extension Installer the files
landed at `extension/tackquote/upload/admin/…`, where nothing autoloads; copied
into the web root by FTP the module never appeared in Extensions > Modules,
because that screen lists only paths the installer recorded
([extension/module.php](https://github.com/opencart/opencart/blob/4.0.2.3/upload/admin/controller/extension/module.php)).
`system/library/tackquote/apiclient.php` could not have loaded under either
method. None of this is a behaviour change for any working install — there could
not have been one.

**OpenCart 3.x is not supported by these files.** OC3 controllers are
un-namespaced (`ControllerExtensionModuleTackquotes extends Controller`, loaded
by filename), there is no `extension/` directory and no PSR-4-ish autoloading,
and `Action`/`Factory` resolve routes differently — the API routes above cannot
exist on OC3 in this form. Porting means an OC3-specific tree, which is not
shipped.

## Quote-only mode (B2B catalog)

**Extensions > Modules > TackQuote > Quote-only store.** Turns the whole storefront
into a B2B catalog: Add to Cart and checkout are refused and shoppers request a
quote instead. Off by default.

### It is refused by the server, not hidden by CSS

The refusal is in PHP, before core's cart controller is constructed. Two event
handlers registered against `catalog/controller/checkout/…/before` rewrite the
route the framework is about to dispatch:

| file | what it does |
|---|---|
| `catalog/controller/quotemode.php` → `guardCart()` | rewrites `checkout/cart.add` and `checkout/cart.edit` to `extension/tack/quotemode.blocked` |
| `catalog/controller/quotemode.php` → `guardCheckout()` | rewrites `checkout/checkout`, `checkout/confirm` and `checkout/confirm.confirm` to `extension/tack/quotemode.notice` |

Why a route rewrite is a refusal and not a suggestion, from OpenCart 4.1.0.4
source rather than from documentation:

```php
system/framework.php:214   $action = '';
system/framework.php:262   $event->trigger('controller/' . $trigger . '/before', [&$route, &$args]);
system/framework.php:268   if (!$action) {
system/framework.php:269       $action = new \Opencart\System\Engine\Action($route);
system/framework.php:275   $output = $action->execute($registry, $args);
```

`$route` reaches the handler **by reference** and the Action is then built from
whatever the handler left in it, so core `checkout/cart.add` is never
constructed and nothing reaches `$this->cart->add()`
(`catalog/controller/checkout/cart.php:286`). The identical event fires from
`system/engine/loader.php:73` for internal `$this->load->controller(…)` calls,
which is what covers `checkout/confirm` being loaded as a sub-controller of the
checkout page. `curl -d 'product_id=42&quantity=1'` gets the JSON refusal, same
as the browser.

The event rows are written by `install()` and are visible under **Extensions >
Events** as `tackquotes_guard_*`. Disabling them there disables enforcement —
that is OpenCart's design, not a bypass this extension can close.

### Who it applies to

`Applies to` — **Everyone** (default), **Guests only** (logged-in customers keep
a normal cart and checkout — the usual B2B setup), or **Selected customer
groups**. Guests are matched against the store default customer group, which is
the group OpenCart already prices them in; their raw `customer_group_id` is `0`,
a sentinel rather than a group (`system/library/cart/customer.php:36`).

An **admin logged into the same browser is exempt**, so a merchant can compare
the real cart and checkout before and after flipping the switch. This mirrors
core maintenance mode, the only other feature that switches the storefront off
for the public but not for staff (`catalog/controller/startup/maintenance.php:29-31`).

`api/*` is never guarded. Admin **Sales > Orders > Add Order** drives
`catalog/controller/api/cart.php`, and TackQuote's own `extension/tack/api/order.add`
places quote-accepted orders — blocking those would stop phone orders and stop
the conversion of the very quotes this mode exists to collect. A test asserts
that no `catalog/controller/api/…` trigger is ever registered.

### The store is never left unable to transact

This is the failure the WooCommerce build nearly shipped: there, the quote button
hung off a hook that only fires *inside* the add-to-cart form, so removing the
cart button would have silently removed the quote button too. OpenCart has the
same coupling in a different shape — `id="button-cart"` is the **only** anchor
the product-page injection has. So:

- The quote controls are injected **first**, and the Add to Cart button is
  removed **second**, re-finding its own anchor in the new string
  (`catalog/controller/event/quote.php`). The two cannot half-happen.
- Quote-only mode **overrides** the "Show beside Add to Cart" placement toggle.
  Honouring it would leave a product page with a dead cart button and no quote
  button.
- If a theme has renamed `id="button-cart"`, the controls are **appended to the
  end of the product page** instead of the usual "inject nothing". The theme's
  own button is left untouched and the POST is refused anyway.
- Enforcement and the CTA are switched on by **one condition**. With no API key
  saved, `isActive()` renders no quote button — so with no API key the cart is
  **not** blocked either, and the settings screen refuses to save quote-only
  mode until a key exists.
- The blocked-checkout page (`catalog/view/template/quote/blocked.twig`) carries
  a "Request a quote" button of its own, plus a link back to the existing basket.

Category and search tiles get their cart button hidden by
`catalog/view/javascript/tack/quote-app.js` and an add-to-quote button in its
place. That is cosmetic only — the server refuses the POST whether or not that
script ran.

### Existing carts and the checkout route

Turning the mode on **does not empty anybody's cart**. A session cart is the
shopper's data, and OpenCart persists carts in `oc_cart` across sessions for
logged-in customers, so "silently deleted" could mean weeks later. `checkout/cart`
and `checkout/cart.remove` stay open so a shopper can still see and clear what
they had.

What the cart cannot do while the mode applies is **grow or convert**: `.add` and
`.edit` are refused (`.edit` is not decoration — without it a one-line cart from
before the switch could be edited to quantity 10 000), and `checkout/confirm`,
the only storefront path to `addOrder()` (`catalog/controller/checkout/confirm.php:280`),
is refused. A pre-existing cart is inert rather than destroyed, and becomes live
again untouched the moment the mode is switched off.

**Known limit:** a third-party payment extension that calls
`$this->model_checkout_order->addOrder()` itself instead of going through
`checkout/confirm` would not be intercepted. Core has no such path — the only
other callers in 4.1.0.4 are `catalog/controller/api/order.php` (exempt by
design) and `catalog/controller/cron/subscription.php` (recurring billing for
subscriptions taken out before the switch). The third-party ecosystem cannot be
enumerated. The invariant that holds unconditionally is the one the feature is
sold on: nothing new can enter the cart.

## Size and color grid

Not in a release yet. On a product with options, shoppers type a quantity for each option
(sizes across, colors down) and add them all to the cart, or to the quote list, at once.

**To use it:** Extensions > Modules > TackQuote > switch on **Size and color grid**. It is off
until you do. The API key needs the `storefront:read` scope as well as `quotes:write`, and
TackQuote must offer the grid: the extension asks its `ping` for `option_grid`, once an hour.
If either is missing, the product page stays exactly as it is.

**"Your API key does not have permission for it"** on the settings page: the key was made before
the grid and has no `storefront:read`. Press **Connect with TackQuote** again to get a new key.
If you paste keys yourself, you can also create a new one in TackQuote under Settings > Developer >
API Keys with both permissions, *Quotes: Write* and *Storefront: Read*, paste it and save. Until
then everything else keeps working with the old key.

- **Prices are your store's own.** The cart charges OpenCart's prices, so the grid shows those:
  option prices, quantity discounts, specials, tax and currency as your store works them out.
  No price is asked of TackQuote.
- **Quantity discounts count every option of the product together,** including what is already
  in the cart. That is how OpenCart's own cart counts them; there is no setting for it.
- **"Show grid prices to visitors"** is on by default. Switch it off and shoppers who are not
  signed in see no price in the grid. Where your store hides prices until sign-in, the grid
  does too.
- **What checkout would refuse is said before it goes in the cart:** an option or product short
  of stock (unless your store sells out of stock items) and the product's minimum quantity.
  Rules you set in TackQuote (smallest quantity, step, largest) are checked too.
- **Calls to TackQuote:** what shoppers type is checked in your store. TackQuote is only asked how a
  product's options lie in the grid and for its quantity rules. The answer is kept 30 minutes, so a
  rule you change in TackQuote shows within 30 minutes. Your store asks at most 60 times in five
  minutes; a product past that shows its usual form until the next visit.
- **Quote-only mode:** the grid stays, and only quotes.
- **No SKU for an option.** OpenCart does not keep one, so a quote line carries the product's
  model and the options in its name: `Work Tee (Size: S, Color: Red)`.
- **No grid**, and the normal form as before, for a product with a text, file, date, time or
  checkbox option; one sold by subscription; a variant of a master product; one with fewer than
  2 or more than 500 combinations. An option that is not required is still chosen in every box;
  a shopper who wants to leave it out uses the form.
- **Where it appears:** after the product's own form. A theme without OpenCart's own
  `button-cart` button inside a form shows no grid.
- **Other extensions** that listen to `checkout/cart.add` are not told about units added from
  the grid. It fills the cart directly, after its own checks.

`catalog/view/javascript/tack/shared/option-grid.js` is a byte for byte copy of TackQuote's
grid file; do not edit it here. `tests/option-grid-test.php` checks its hash. The grid's words
are in `catalog/language/en-gb/module/option_grid.php`; copy that file to your language's folder
to translate them. Until you do, the grid is in English.

## Registration policy, errors and lifecycle (1.6.0)

- **Registration policy.** The request form renders the company details and questions the
  seller requires, from TackQuote's `GET /integrations/opencart/registration-config`
  (cached five minutes). An older TackQuote answers 404 and the form keeps its built-in
  fields. TackQuote still validates every answer.
- **Shopper errors.** A failed request shows one fixed line from the language file
  (`error_unavailable`), or for 400 and 422 the fields to check by the store's own names
  (`error_check`). Only a sentence about the seller's own questions ("Industry is required.")
  is shown as TackQuote wrote it. The original goes to the store's error log.
- **Revoked key.** A `401` with `code: api_key_invalid` caches a flag that hides the
  storefront buttons. A successful Test connection clears it; a new key starts clean.
- **Lifecycle.** Switching the module's Status sends `activated` or `deactivated`, and
  uninstall sends `uninstalled` (3 s, never blocks), then revokes the key when Connect with
  TackQuote issued it. OpenCart gives a module only `install()` and `uninstall()`, so the
  Status switch is the enable and disable.

## Build

```
bash scripts/package.sh
```

produces two artifacts in `dist/` (pass a directory to override):

| File | What it is |
|------|------------|
| **`tack.ocmod.zip`** | What a merchant installs. `install.json` + `admin/` + `catalog/` + `system/` at the zip root. **The filename sets the extension code — do not rename it.** |
| `tack-opencart-source.zip` | Optional source-only archive for GitHub Releases (adds `README.md`, wrapped in an `opencart/` folder, `marketplace/` excluded). **Not installable** by OpenCart's installer. |

To build just the installable one by hand:

```
mkdir -p dist
zip -r dist/tack.ocmod.zip install.json admin catalog system
```

## Tests

```
php tests/run.php
node tests/option-grid-browser.test.js
```

No composer, no phpunit, no database, no store — OpenCart is not a composer
package and this extension ships no dependency manifest, so the runner is
self-contained and stubs only the slice of OpenCart 4's engine the admin
controller touches (`Controller::__get()` resolving out of a Registry).

It covers the **save path**, because that is where the 1.2.1 defects lived and
every one of them was invisible to manual clicking: the setting persisted
correctly each time, and the bug was in what came *back*. So the assertions are
about the response and about whether anything was written at all — a permission
denial must produce `error.warning` and write nothing, a bad URL must produce
`error.api_url` and write nothing, a good save must return `success` as JSON and
not a redirect. It also guards the invariants that are easy to undo by accident:
no `innerHTML` sink in the admin template, no stored secret reaching the view,
the `module_tackquotes` setting group, and the namespace-derived extension code
still matching `tack.ocmod.zip`.

Checked against the pre-fix tree: 13 of the 15 fail on it. A suite that passes
both before and after is not testing anything.

**Quote-only mode** adds 38 more (67 total). They assert the two claims the
feature actually makes, and both were mutation-tested — 10 deliberate breaks,
all 10 compiled and all 10 were caught:

| break | caught by |
|---|---|
| `guardCart()` stops rewriting the route | *a crafted add-to-cart POST never reaches core cart controller* |
| scope "guests" inverted | *scope "guests" lets approved B2B customers keep the cart* |
| the API-key condition dropped from the rule | *WITHOUT AN API KEY the cart is NOT blocked* |
| the no-anchor fallback removed | *a theme that renamed the cart button still gets a quote CTA* |
| the placement toggle can silence the CTA again | *quote-only overrides the placement toggle* |
| the admin-preview exemption forced off | *an admin logged into this browser keeps cart and checkout* |
| the `cart.add` guard row never registered | *install() registers the guard rows* |
| the CTA renders as nothing while the button is removed | *removes Add to Cart AND leaves the quote CTA in its place* |
| the Add to Cart button never removed | same test, other direction |
| the guard pointed at `api/cart.add` | *no guard is ever registered against an api/ route* |

The dispatch test does not mock the framework's contract, it reproduces it: the
value it asserts on is literally the route OpenCart would construct and execute
(`system/framework.php:262-269`).

## Install

1. **Extensions > Installer** → upload `tack.ocmod.zip`, then click Install.
2. **Extensions > Extensions**, filter by **Modules**, find **TackQuote**, click
   the **+** (install), then the **pencil** (edit).
3. Fill in:
   - **TackQuote API URL** — `https://api.tackquote.com/v1`.
   - **TackQuote API Key** — TackQuote → Settings → Developer → API Keys. Used by
     the storefront button. Click **Test connection**.

     > **The key must carry the `quotes:write` scope.** *Test connection* uses the unscoped `ping` route, so a key without it passes the test and then fails every real quote submission with a 403.
   - **Catalog / order feed token** — *optional; only needed for catalog/order
     sync.* Generate a long random URL-safe string (`openssl rand -hex 32`),
     paste it here **and** into TackQuote → Settings → Integrations → OpenCart.
     Leave it empty and the feed routes answer `503 feed_disabled`.
   - **Status** → Enabled. Save.
4. **Design > Layouts** → the layout used by the **Product** route → add the
   **TackQuote** module to a position such as "Content Bottom". OpenCart has no
   built-in hook next to Add to Cart, so layout assignment is the standard
   (and theme-update-safe) way to place storefront module output; that is a
   genuine extra step compared with WooCommerce/PrestaShop.

To switch the feed off later, save the token field with a single dash (`-`).

## The feed routes

All three require `Authorization: Bearer <feed token>` and fail **closed**: with
no token configured they answer `503`, never an open feed. The token is compared
with `hash_equals()`.

### `GET index.php?route=extension/tack/api/product.list`

```json
{ "products": [ { "product_id": 42, "model": "MDL-42", "sku": "SKU-42",
                  "name": "Widget", "description": "…", "price": "100.0000",
                  "special": "80.0000", "image": "catalog/demo/widget.jpg",
                  "status": "1", "quantity": 7 } ],
  "total": 1, "page": 1, "limit": 0,
  "truncated": false, "next_page": null, "next_limit": null }
```

- **Unpaginated by default, and still complete.** TackQuote's `syncProducts()`
  makes one call with no paging, so a default page size here would silently
  import the first page and report success. `page`/`limit` are honoured if sent.
- **Bounded internally.** The default path reads that complete catalog in
  250-row chunks rather than one unbounded statement, so neither the buffered
  result set nor the correlated `special` subquery is evaluated against the whole
  table at once. It stops early only past 5,000 products, and then says so:
  `truncated: true` with `next_page`/`next_limit` giving the exact request that
  resumes the walk, and `total` giving what remains. `truncated` is `false` on
  every normal response — a caller never has to compare `products.length`
  against `total` to find out it was handed a partial catalog.
- `next_page` is always paired with `next_limit`, because a page number is
  meaningless without the size it is counted in.
- Scoped to the connected store via `product_to_store`.
- **Disabled products are included** with `status: "0"` so TackQuote deactivates
  its copy instead of leaving a stale product live.
- `special` is the live special price for the store's default customer group
  (same subquery core's catalog model uses), or `false` — never `0`, which would
  read as a free product.

### `GET index.php?route=extension/tack/api/order.list&page=1&limit=50`

```json
{ "orders": [ { "order_id": 51, "order_status": "Complete", "total": "99.5000",
                "currency_code": "EUR", "base_currency": "USD",
                "currency_value": "0.92000000", "paid": true, "date_added": "2026-02-02T10:00:00+00:00",
                "comment": "…",
                "products": [ { "product_id": 42, "name": "Widget",
                                "model": "MDL-42", "quantity": 2,
                                "price": "49.7500" } ] } ],
  "total": 51, "page": 1, "limit": 50 }
```

- `limit` defaults to 50, caps at 250. Ordered by `order_id` **ASC** so orders
  placed mid-walk cannot shift the window and hide a row.
- Excludes `order_status_id = 0` — OpenCart's "missing order" state (an
  abandoned confirm step), not revenue.
- `total` and line `price` are **converted into the order's own currency**
  (`× currency_value`), because OpenCart stores them in the store's default
  currency and reporting the raw number next to `currency_code` would label a
  EUR order with a USD amount.
- `base_currency` is the store's default currency, and `currency_value` the rate stored on the
  order, exactly as in the column. Where that is 0, less, or empty, the amounts are still in
  `base_currency`. If that is not the order's own currency, TackQuote lists the order as an error
  of the sync instead of recording a wrong amount.
- `paid` says whether the order's status is one you chose in the module's settings under *Order
  statuses that mean the order is paid*. It is left out while you have chosen none, as installed;
  TackQuote then goes by the name of the status, such as Complete or Paid. TackQuote reads orders every
  2 hours, so also choose the statuses a paid order moves on to, such as Shipped.
- `date_added` is ISO-8601 with an offset, not a bare MySQL `DATETIME`.

### `GET index.php?route=extension/tack/api/order.capabilities`

`{ "capabilities": ["priced_orders"] }`, or an empty list on a store that cannot hold the lock
and the table below (PostgreSQL has no `GET_LOCK()`). TackQuote asks this before it places an order, and
`product.list` answers the same list. An extension without it gets `order.add`, as before.

### `POST index.php?route=extension/tack/api/order.priced`

The order of an accepted quote, at the prices the buyer accepted. JSON body:

```json
{ "reference": "tqo_0123456789abcdef01234567",
  "customer": { "email": "buyer@acme.com", "firstName": "Bea", "lastName": "Buyer" },
  "currency": "EUR", "note": "TackQuote Q-000123",
  "lines": [ { "productId": 7, "option": "5:50,6:60", "quantity": 10, "unitPrice": "17.9910", "lineTotal": "179.91" } ],
  "discount": "5.00", "charges": "0.00", "shipping": "12.00", "tax": "8.00", "total": "194.91" }
```

Amounts are text in the order's currency, and prices are without tax. `option` names the chosen
options as the size and color grid does (`<product option id>:<product option value id>`), and can be left out.

- **The agreed prices are TackQuote's.** The route takes the same feed token as the others, which
  no shopper's browser ever holds. The products, the options, the currency and the sum are checked
  against this store.
- **Never at another total.** The unit price times the quantity must be the line total, and the
  lines, discount, charges, shipping and tax must add up to the total, in the currency's own
  decimals. If not, nothing is written and the answer names the line:
  `{ "error": "…", "code": "line_total_mismatch", "line": 0 }`.
- **Sent twice, placed once.** The `reference` and its order are kept in the extension's own table
  `tackquote_order`, which survives an edit of the order. A second request answers `200`,
  `"replayed": true` and the order already placed, with `"cancelled": true` when the store has
  cancelled it since. An order deleted in the store is refused (`order_deleted`), not placed again.
  The table is made on install and on first use, and stays when the extension is uninstalled.
- **The order is finished whatever its email does.** OpenCart sends the order email before it gives
  the order its status. If the mail server refuses or is away, the order is still placed, the reason
  is in the store's error log, and the answer has `"warnings": ["confirmation_email_not_sent"]`: that
  email is not sent again, so write to the buyer yourself. An error of anything else that acts on
  new orders, such as another extension or the store's own alert email, does not stop the order
  either: the answer has `"store_handler_failed"` in `warnings`, and the log names its route.
- An order that stopped halfway answers `500` with the code `order_not_finished`, without paths or
  other details. The next request finishes the same order, under the same number.
- **If the server dies in the middle of finishing an order**, the next request finishes it, and
  OpenCart can take its products from stock twice. When the log of your store or server shows that
  it stopped at such a moment, check the stock of the products on that order.
- **An edit changes the money.** Saving an edit in Sales > Orders makes OpenCart calculate the
  order again at the store's own prices, without the quote's discount, shipping or tax.
- `billingAddress` and `shippingAddress` (`firstName, lastName, company, street, street2, city,
  region, postcode, country, phone`, country as its ISO code) are written to the order when the
  quote has them. What the quote does not have stays blank.
- The quote's discount and other charges are order total rows of OpenCart's `handling` type,
  because that one never writes to the customer's account. Shipping and tax have their own rows.
- The quote buttons also let a shopper tick boxes, type a text, pick a date or upload a file. Such a
  choice is kept in the extension's table `tackquote_choice`, and the quote line points to it. The
  order gets the ticked boxes, texts and dates; an uploaded file it does not get.
- A product with an option that could not be placed, or with a required one the quote does not name,
  is still placed, and its line is in `options_missing`; TackQuote tells the seller to choose it.
  `options_missing_names` has the names of those options for each line, optional ones too.
- The table `tackquote_choice` is made on install and on first use. It stays when the extension is
  uninstalled, because open quotes point to it.
- **Privacy.** `tackquote_choice` can hold text that shoppers typed and the names of their files, but
  not who they are. The store cannot know which quotes are still open, so a row is deleted 24 months
  after it was last part of a quote request, when a new one is kept. An order placed after that names
  the options as missing. To remove a text sooner, delete its row in the database.
- Status, email and customer account are as for `order.add` below.

### `POST index.php?route=extension/tack/api/order.add`

The request an older TackQuote sends, and the one for an order without agreed totals.

Body is `application/x-www-form-urlencoded`:
`firstname, lastname, email, comment, currency_code, products[i][product_id], products[i][quantity]`.

- Written through OpenCart's own `checkout/order` model (`addOrder()` +
  `addHistory()`), not hand-rolled INSERTs, so order/product/total rows and
  stock handling stay consistent with the rest of OpenCart.
- **Prices always come from this store's catalog.** The request carries none and
  none would be honoured — an endpoint that let the caller name its own price
  would be a discount oracle for anyone who obtained the token.
- Unknown or disabled product ids **reject the whole order** rather than placing
  a short one.
- An unknown/disabled `currency_code` is refused rather than defaulted.
- If the order email fails, the order is placed all the same and `warnings` says so, as above.
- The order lands on the store's configured default order status
  (`config_order_status_id`), so the merchant sees a real order. OpenCart emails
  the buyer its own order confirmation at that moment, as for any new order:
  `notify = false` keeps out only the later status emails. The email's first sentence and payment
  method say that payment is as agreed on the quote. On a store whose language this extension does
  not ship, OpenCart's own sentence stays and the payment method is "TackQuote".
- The order is attached to an existing customer account when the email matches
  exactly; **no account is created** (guest order, `customer_id = 0`, otherwise).
- **No tax is calculated.** There is no shipping/payment address to resolve a
  tax zone from, so OpenCart's tax rules cannot be applied honestly; TackQuote
  is the system of record for tax on a quote. Recorded, not guessed.

## Known gaps

- **`checkoutUrl`.** `OpenCartService.createOrder` hands back
  `index.php?route=checkout/checkout`. That route exists, but it renders the
  *visitor's own session cart* and bounces when that cart is empty, so a buyer
  following the link only lands somewhere useful if their session already has
  the items. Seeding a stranger's session from a server-to-server call is not
  something OpenCart supports.
- **Subscriptions and vouchers** are not carried by either order route, and `order.add`
  carries no product options.
- **Multi-store.** The feed is scoped to the store OpenCart resolves for the
  request host. A second storefront needs its own TackQuote connection.
- **No OpenCart Marketplace listing** and no OC3 package.
- **`order-sync`** (`POST /v1/integrations/opencart/order-sync` on the TackQuote
  side) still has no caller in this extension — order import happens through
  `order.list` above instead.
- **Quote-only mode and third-party payment extensions.** See the known limit
  under "Existing carts and the checkout route" above.
- **Quote-only mode needs `install()` to have run since 1.3.0.** The guard event
  rows are added by `install()`, which OpenCart calls when the extension is
  installed or the module re-enabled. A merchant who upgrades the files in place
  without re-installing gets the settings but no enforcement. Re-install from
  Extensions > Installer, or check Extensions > Events for five
  `tackquotes_guard_*` rows.
- **Enter-to-submit on the product page.** In quote-only mode the Add to Cart
  button is removed but core's `<form id="form-product">` remains, so pressing
  Enter in the quantity field still fires its submit handler. The POST is refused
  server-side; the stock inline handler has no `#error-warning` element, so the
  refusal is not drawn on that page. Server-side correct, cosmetically silent.
- Structural claims above are cited to the OpenCart 4.0.2.3 source.
