<?php
// Heading
$_['heading_title'] = 'TackQuote';

// Text
$_['text_extension'] = 'Extensions';
$_['text_home'] = 'Dashboard';
$_['text_success'] = 'Success: You have modified TackQuote settings!';
$_['text_edit'] = 'Edit TackQuote';
$_['text_enabled'] = 'Enabled';
$_['text_disabled'] = 'Disabled';
$_['text_test_success'] = 'Connected to TackQuote successfully.';
// The ping could not run (network error, timeout, a TackQuote error, or a TackQuote API
// at a /v1 URL without the ping route) but TackQuote's own /health answered, so the key
// itself was never checked. Never "Connected".
$_['text_test_key_unchecked'] = 'TackQuote is reachable, but the API key could not be checked. Try again in a few minutes.';

// Entry
$_['entry_status'] = 'Status';
$_['entry_api_url'] = 'TackQuote API URL';
$_['entry_api_url_help'] = 'Default is https://api.tackquote.com/v1. Change only if TackQuote support gives you a custom or staging API base URL (include the /v1 path, no trailing slash).';
$_['entry_api_key'] = 'TackQuote API Key';
$_['entry_api_key_help'] = 'Create an API key in TackQuote under Settings > Developer > API Keys — the same kind of key the WooCommerce and PrestaShop plugins use.';
$_['entry_api_key_saved'] = 'Saved key: %s. Leave unchanged to keep it, or paste a new key to replace it.';
$_['entry_connector_token'] = 'Catalog / order feed token';
$_['entry_connector_token_help'] = 'Optional. Paste a long random secret here and the SAME secret into TackQuote under Settings > Integrations > OpenCart ("API key"). It lets TackQuote read your catalog and orders and place quote-accepted orders. Leave empty to keep that feed switched off.';
$_['entry_connector_token_saved'] = 'Saved token: %s. Leave unchanged to keep it, paste a new token to replace it, or enter a single dash (-) to switch the feed off.';
$_['entry_button_label'] = 'Button label';
$_['entry_button_label_help'] = 'Text shown on the storefront button, e.g. "Request a Quote" or "Get a B2B quote".';
// Was: "After saving, add the TackQuote module to a Product-page layout position…". That was
// the only way to show the button until 1.2.0, and it is now the FALLBACK — leaving it as the
// instruction would have merchants placing a second, duplicate button under the description.
$_['entry_button_help'] = 'Saving is enough: with "Show beside Add to Cart" enabled the quote buttons appear on every product page automatically. Assign the "TackQuote" module to a layout position under Design > Layouts only if your theme has renamed the core Add to Cart button, or if you want the buttons somewhere else on the page.';

// Button
$_['button_test'] = 'Test connection';
$_['button_save'] = 'Save';
$_['button_cancel'] = 'Cancel';

// Error
$_['error_permission'] = 'Warning: You do not have permission to modify TackQuote!';
$_['error_api_url'] = 'Please enter a valid TackQuote API URL (e.g. https://api.tackquote.com/v1).';
$_['error_api_key'] = 'Enter or save a TackQuote API key before testing the connection.';
$_['error_test_connection'] = 'Could not connect to TackQuote: %s';
// The ping 404'd and TackQuote's own /health answered at that host: the URL is wrong.
$_['error_test_wrong_address'] = 'TackQuote answered, but not at the API address: check the TackQuote API URL setting (it should end in /v1).';
$_['error_test_key_rejected'] = 'TackQuote rejected this API key. Check it in TackQuote under Settings > Developer > API keys.';
// Rendered by the Test connection button when the admin AJAX call itself fails
// (network error, session expired, endpoint 500) rather than returning JSON. This
// was the one hard-coded English string left in the template; OpenCart's own
// guidance is "Internationalization: use language files for all text"
// (<https://docs.opencart.com/developer-guide/extensions> § Best Practices).
$_['error_ajax'] = 'Could not reach the admin ajax endpoint.';

// Storefront placement (1.2.0)
$_['entry_add_label'] = 'Add-to-Quote label';
$_['entry_add_label_help'] = 'Text on the button that adds a product to the quote list, e.g. "Add to Quote".';
$_['entry_inline_button'] = 'Show beside Add to Cart';
$_['entry_inline_button_help'] = 'Places the quote buttons directly after the Add to Cart button on product pages. Uses a storefront view event, so no theme files are edited. If your theme has renamed the core Add to Cart button (id="button-cart"), nothing is injected and the page is left untouched — assign the TackQuote module to a layout position under Design > Layouts instead.';
$_['entry_quote_list'] = 'Multi-product quote list';
$_['entry_quote_list_help'] = 'Lets a buyer collect several products and request one quote for all of them, like a cart. The list is held in the browser and never touches the OpenCart cart. With this off, each request covers a single product.';
$_['entry_listing_button'] = 'Add-to-Quote on category tiles';
$_['entry_option_grid'] = 'Size and color grid';
$_['entry_option_grid_help'] = 'On a product with sizes, colors or other options to choose from, shoppers can type a quantity for each option and add them all to the cart, or to the quote list, at once. Prices are the ones your store charges. Products with a text, file, date or checkbox option, and products sold by subscription, keep the normal form.';
$_['text_option_grid_needs_key'] = 'The size and color grid is switched on, but shoppers do not see it because your API key does not have permission for it. Press "Connect with TackQuote" again to get a new key. If you pasted a key yourself, you can also create a new one in TackQuote under Settings > Developer > API Keys with the permissions "Quotes: Write" and "Storefront: Read", paste it below and save. Everything else keeps working.';
$_['entry_paid_statuses'] = 'Order statuses that mean the order is paid';
$_['entry_paid_statuses_help'] = 'TackQuote marks a quote paid when its order reaches one of these statuses. Choose only statuses you use after the money has arrived, and the ones an order moves on to from there. Leave empty and TackQuote goes by the name of the status: Complete or Paid.';
$_['entry_grid_visitor_prices'] = 'Show grid prices to visitors';
$_['entry_grid_visitor_prices_help'] = 'Turn this off to hide prices in the grid until the shopper signs in. The rest of your store does not change.';
$_['entry_listing_button_help'] = 'Adds a compact add-to-quote button beside the cart/wishlist/compare buttons on category and search results. Requires the quote list to be enabled.';

// ── Quote-only / B2B catalog mode (1.3.0) ────────────────────────────────────────────────
$_['entry_quote_only'] = 'Quote-only store (B2B catalog)';
$_['entry_quote_only_help'] = 'Turns the whole storefront into a B2B catalog: Add to Cart and checkout are REFUSED BY THE SERVER, and shoppers request a quote instead. This is enforced in PHP, not by hiding buttons, so a crafted request cannot get around it. Existing carts are not emptied — they simply cannot grow or be checked out — and admin API order creation (Sales > Orders > Add Order, and TackQuote converting an accepted quote) keeps working. While you are logged into this admin panel your own storefront session keeps its cart, so you can compare both.';
$_['entry_quote_only_scope'] = 'Applies to';
$_['entry_quote_only_scope_help'] = 'Who sees the quote-only storefront. "Guests only" is the usual B2B setup: the public gets a catalog, and approved customers who have logged in keep a normal cart and checkout.';
$_['text_scope_all'] = 'Everyone';
$_['text_scope_guests'] = 'Guests only (logged-in customers keep the cart)';
$_['text_scope_groups'] = 'Selected customer groups';
$_['entry_quote_only_groups'] = 'Customer groups';
$_['entry_quote_only_groups_help'] = 'Used only when "Applies to" is set to selected customer groups. Visitors who are not logged in are matched against the store default customer group (System > Settings > Option > Customer Group), which is the group OpenCart already prices them in.';

// Error
$_['error_quote_only_groups'] = 'Choose at least one customer group, or set "Applies to" back to Everyone or Guests only.';
$_['error_quote_only_api_key'] = 'Save a TackQuote API key before switching on quote-only mode. Without a key no quote button is rendered, so enforcing quote-only would leave your storefront with no way to buy AND no way to request a quote.';

// ── Connect with TackQuote (1.5.0) ───────────────────────────────────────────────────────
// Connect asks TackQuote for this extension's API key instead of a key you copy. The
// paste-a-key field above keeps working exactly as before.
$_['entry_connect'] = 'Connect with TackQuote';
$_['entry_connect_help'] = 'Sign in to TackQuote (or create a free workspace) and approve: TackQuote creates this extension\'s API key and it is saved here, with nothing to copy. It counts as one of your TackQuote plan\'s storefronts. Your store must use https. You can still paste a key instead.';
$_['button_connect'] = 'Connect with TackQuote';
$_['button_disconnect'] = 'Disconnect';
$_['text_connect_connected'] = 'Connected to TackQuote. The connection test passed.';
$_['text_connect_connected_workspace'] = 'Connected to TackQuote (workspace: %s). The connection test passed.';
$_['text_connect_connected_untested'] = 'TackQuote sent an API key and it was saved, but the connection test did not pass.';
$_['text_connect_cancelled'] = 'TackQuote was not connected. Nothing changed.';
$_['text_connect_unverified'] = 'TackQuote was not connected: this sign-in could not be verified, expired, or was already used. Nothing was changed. Press Connect with TackQuote again.';
$_['text_connect_not_finished'] = 'TackQuote was not connected: the sign-in did not finish. Nothing was changed. Press Connect with TackQuote again.';
$_['text_connect_no_code'] = 'TackQuote was not connected: the sign-in response carried no usable code. Nothing was changed. Press Connect with TackQuote again.';
$_['text_connect_no_key'] = 'TackQuote answered without a usable API key, so nothing was changed. Press Connect with TackQuote again, or paste an API key.';
$_['text_connect_https_required'] = 'Connect needs your store to use https. Paste an API key instead, or switch your store to https.';
$_['text_connect_admin_shape'] = 'Connect needs your OpenCart admin to be one folder under your store address. Paste an API key instead.';
$_['text_connect_bad_consent_url'] = 'TackQuote answered with a sign-in address this extension will not open, so nothing was changed. Check the TackQuote API URL, or paste an API key instead.';
$_['text_connect_unreachable'] = 'Could not reach TackQuote, so nothing was changed. Check the TackQuote API URL, then try again in a few minutes.';
$_['text_connect_unsupported'] = 'This TackQuote server does not support Connect with TackQuote for OpenCart. Paste an API key instead.';
$_['text_connect_busy'] = 'TackQuote is busy or unavailable right now, so nothing was changed. Try again in a few minutes.';
$_['text_connect_plan'] = 'TackQuote did not connect this store: your TackQuote plan does not allow it. Nothing was changed on this store.';
$_['text_connect_refused_start'] = 'TackQuote refused to start connecting this store, so nothing was changed.';
$_['text_connect_refused_code'] = 'TackQuote refused the sign-in code: it is invalid, expired or already used. Nothing was changed.';
$_['text_disconnect_nothing'] = 'No API key is saved, so there was nothing to disconnect.';
$_['text_disconnect_revoked'] = 'Disconnected. The API key was removed from this store and revoked in TackQuote.';
$_['text_disconnect_pasted'] = 'Disconnected. The pasted API key was removed from this store. It keeps working in TackQuote until you revoke it there under Settings > Developer > API Keys.';
$_['text_disconnect_unconfirmed'] = 'Disconnected on this store, but TackQuote did not confirm the key was revoked. Revoke it in TackQuote under Settings > Developer > API Keys.';
$_['error_disconnect_quote_only'] = 'Switch quote-only mode off and save before disconnecting. Without an API key no quote button is shown, so a quote-only store would have no way to buy or to request a quote.';
