<?php
// Storefront strings. Every string the JS shows is passed in from here through the drawer
// template's config attribute — the app file contains no English of its own, so a merchant
// translating this file translates the whole buyer-facing flow. (The one exception is the
// network-failure fallback, which fires when the page cannot reach the store at all.)

// Buttons
$_['button_default_label'] = 'Request a Quote';
$_['button_add_to_quote']  = 'Add to Quote';
$_['button_send']          = 'Send request';
$_['button_next']          = 'Continue';
$_['button_back']          = 'Back';
$_['button_close']         = 'Close';
$_['button_view_quote']    = 'View your quote';

// Panel
$_['text_drawer_title']    = 'Your quote';
$_['text_drawer_empty']    = 'Your quote list is empty. Use “Add to Quote” on a product to start one.';
$_['text_step_items']      = 'Items';
$_['text_step_details']    = 'Your details';
$_['text_step_done']       = 'Done';
$_['text_review_hint']     = 'Prices are confirmed by the seller — the quote you receive is the priced one.';
$_['text_items_count']     = 'items';
$_['text_price_on_request'] = 'Price on request';
$_['text_added']           = 'Added to your quote list.';
$_['text_remove']          = 'Remove';

// Form fields
$_['text_email']           = 'Email';
$_['text_first_name']      = 'First name';
$_['text_last_name']       = 'Last name';
$_['text_company']         = 'Company';
$_['text_telephone']       = 'Phone';
$_['text_quantity']        = 'Quantity';
$_['text_note']            = 'Note (optional)';
$_['text_success']         = 'Quote request sent. Check your email for a link to the quote.';

// Errors
$_['error_email']          = 'A valid email address is required.';
$_['error_product']        = 'No product to quote.';
$_['error_empty_list']     = 'Your quote list is empty.';
$_['error_too_many']       = 'A quote can hold up to 50 different products. Please split this into more than one request.';
$_['error_too_many_options'] = 'A quote can hold up to 500 different options. Please split this into more than one request.';
$_['error_option']         = 'One of the options on your list is no longer available. Remove it and try again.';
// %1$s is the product, %2$s the names of its options that still need an answer.
$_['error_choose']         = 'Choose or fill in the options of %1$s first: %2$s.';
$_['error_option_gone']    = 'One of these options is no longer available. Reload the page and choose again.';
$_['error_list_full']      = 'Your quote list is full. Send this request first, then start another.';
$_['error_throttled']      = 'Too many quote requests from this browser. Please wait a few minutes and try again.';
$_['error_throttled_form'] = 'You have sent many quote requests in a short time. What you filled in is still here. Please wait a few minutes and send it again.';
$_['error_not_configured'] = 'TackQuote is not configured on this store yet.';
// What TackQuote refused, in the store's words. %s is the names of the fields, from above.
$_['error_check']          = 'Please check these details. They may be missing, too long or not valid: %s.';
$_['error_company_only']   = 'This store sells to businesses only. Please enter your company name.';
$_['error_work_email']     = 'Please use your company email address. Personal and temporary email addresses are not accepted here.';
$_['text_note_name']       = 'Note';
// Lane n10 G4: the one line a shopper sees for any other failure.
$_['error_unavailable']    = 'We could not send your quote request right now. Please try again later or contact the store.';
$_['text_registration']    = 'Details the store asks for';

// An order TackQuote places for an accepted quote, in the store's email and order pages.
$_['text_order_payment']   = 'As agreed on the quote';
$_['text_order_greeting']  = 'Thank you for your order. It was placed from the quote you accepted. Payment is as agreed on that quote.';

// ── Quote-only / B2B catalog mode ────────────────────────────────────────────────────────
// Shown when the storefront refuses a cart or checkout request because the store is running
// as a quote-only B2B catalog. `error_quote_only` is returned as JSON `error.warning`, which
// is the key OpenCart's own ajax handler renders as a banner
// (catalog/view/javascript/common.js:134-135). The rest render the blocked-checkout page.
$_['error_quote_only']          = 'This store is quote-only. Add products to your quote list and request a price instead of checking out.';
$_['text_quote_only_heading']   = 'This store works by quote';
$_['text_quote_only_body']      = 'Checkout is not available here. Tell us what you need and we will send you a priced quote, usually within one business day.';
$_['text_quote_only_cart_link'] = 'View the items already in your basket';
$_['button_continue_shopping']  = 'Continue shopping';
$_['text_home']                 = 'Home';
