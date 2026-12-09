=== Barista Orders ===
Requires at least: 6.5
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2.48.0
License: GPLv2 or later

Run a coffee bar at home: guests order drinks from their phones and you make them from a live queue, all inside WordPress.

== Description ==

For hosting, not for selling: a party, a brunch, friends staying for the weekend. Barista Orders is not a point-of-sale system. It has no prices, payments, receipts, tax or staff accounts, and it isn't built or tested for a real café or any business.

Two blocks:

* **Barista Order Form** (for guests). Build a drink, "Add to order", add more drinks, then pick when they'd like it (ASAP / In 15 / 30 / 45 min / Set a time) and a name once for the whole order. The confirmation shows live status: Received → Preparing → Ready.
* **Barista Queue** (for whoever is making the drinks). A card per drink to make, sorted by pickup time with countdowns, and a pickup shelf that groups each order back together as its drinks are finished; search by name or code, sort by pickup time, order placed or name, and filter by drink. Tap Start → Complete (with Undo), or drag cards between columns (press and hold to drag on touch screens). Chime on new orders, keep-screen-on, and an Open · Break · Closed control for ordering. Works on phones (tabs), small tablets such as iPad mini (two columns plus a completed row) and larger screens (three columns).

Also:

* The menu lives in WP admin (Barista → Menu): drinks, milks and sweeteners, show/hide, order, and "needs milk" (customers must pick a milk for that drink). Clear the whole menu in one step, with Undo.
* Sweetener amounts: give a sweetener a unit (pump, squeeze, tsp…), a default and a max, and customers choose how many with − / +. Featured drinks can start at their own amount (a London Fog with 1 pump of vanilla). Sweeteners with no unit are just picked, as before.
* Featured drinks: ready-made combinations (e.g. Vanilla Latte = Caffè Latte + Vanilla Syrup) shown as quick picks at the top of the order form, optionally grouped (Coffee, Tea). The barista sees the featured name with the base drink.
* Import the menu from a Google Sheet link (optionally with a Google API key), an Excel workbook (.xlsx) or a CSV file, with a preview and warnings before anything is replaced. Optional hourly re-import from the sheet.
* Barista → Orders lists every order, with CSV export. Archive orders to keep them in WordPress but out of the Barista Queue, restore them, or delete them permanently.
* Both blocks match your theme's buttons (colour, corners, font) automatically; override the accent in each block's Styles tab. Every label is editable.

== Setup ==

1. Install and activate.
2. Barista → Menu: check the menu, or import it from a Google Sheet, an Excel workbook or a CSV.
   Recommended: download the template from the Menu page. It has one tab each for Drinks (Name, Active, Sort, Needs Milk), Milks (Name, Active, Sort), Sweeteners (Name, Active, Sort, Unit, Default, Max), and Featured (Name, Base Drink, Sweetener, Sweetener Amount, Milk, Needs Milk, Group, Description, Active, Sort). Every tab can also have a Sold Out column (TRUE greys the item out). A tab named Syrups still works for sweeteners. A missing tab leaves that part of the menu as it is.
   The original one-tab layout still works: Category (Drink, Milk or Sweetener), Value (the name), and optionally Active, Sort and Milk (TRUE = needs milk).
   For a Google Sheet, share it as "Anyone with the link" (Viewer) and paste its link.
3. Add the "Barista Order Form" block to the customer page.
4. Add the "Barista Queue" block to another page, then set that page to Password protected (Status & visibility). Give baristas that password. Administrators can always open it.
5. On the barista device: open the page, tap anywhere once so the browser allows the new-order chime (sound is on by default), and tap Keep screen on.

If your host or a caching plugin caches pages, the barista page is marked as not cacheable, and the order form checks live whether ordering is open.

== Shortcode ==

[barista_order_form]

Override any label with the block attribute name in snake_case, for example:

[barista_order_form drink_label="Pick your drink" submit_label="Send order"]

== Changelog ==

= 2.48.0 =
* Order form: a Clear button in the order bar empties the drink being built in one tap and goes back to the top of the menu. It appears once a drink is picked, beside the drink's name. There's no "Are you sure?": the bar shows "Vanilla Latte cleared. Undo" for 10 seconds, and Undo puts the drink back exactly as it was. Drinks already in Your order are never touched.
* The button's wording is in the block settings ("Clear" button), or clear_label in the shortcode.

= 2.47.2 =
* Order form: what has sold out since the page was opened is greyed out within seconds, without a reload. A basket drink that includes it says so ("Oat just sold out. Edit or remove this drink."), and Edit asks that question again.
* Order form: no more double orders on flaky Wi-Fi. If the café's answer gets lost and Place order is tapped again, the order already placed is confirmed instead of a second one being taken. Place order also gives up after 20 seconds rather than hanging.
* Order form: a featured drink is no longer refused because the milk it starts with sold out, when the customer picked another milk.
* Barista Queue: with two devices, a tap on a screen that's a few seconds behind no longer undoes what the other device just did, or brings back an order the other device cancelled or archived. The stale screen says "Already changed on another device" and catches up.
* Barista → Menu: saving a Menu or Featured page that was opened before the menu changed somewhere else (another tab or device, or an import) no longer overwrites the newer version. Nothing is saved, and the page reloads with the current menu.
* Barista → Settings: saving an old Settings tab no longer resets Open / Break / Closed. The state only changes when it's changed on that page.
* Import: Preview no longer saves the sheet link, API key or "Re-import every hour" before Replace is clicked; Cancel leaves them as they were. A new "Turn off hourly re-import" button stops it without importing.
* Import: the hourly re-import keeps Sold out ticks made by hand in Barista → Menu. A manual import still takes the sheet's values.

= 2.47.1 =
* Fix: the order limit could lock out everyone on the same Wi-Fi. Its 10 minutes started again with every order, so on a busy day the count never emptied and, after about 50 orders from one network, every customer was told "Too many orders from this device". The 10 minutes now run from the first order, and only orders that go through are counted.
* Barista Queue: a request that hangs (Wi-Fi dropping out) gives up after 15 seconds and says so, instead of leaving the queue frozen with no warning.
* Barista Queue: if an administrator's sign-in runs out while the queue is open, the queue carries on with the page password. On a page with no password it says "Your sign-in has expired. Reload this page." instead of "Can't reach the site".
* Barista Queue: a double tap on Start or Complete no longer also moves the drink that slides into its place.
* Barista Queue: Undo puts back only the drinks that tap moved, not drinks another device has finished since.
* Order form: "Place another order" keeps the remembered name filled in.
* Order form: an answer with no order code (a firewall or challenge page, say) is treated as "not placed" and keeps the basket, instead of showing an empty confirmation.

= 2.47.0 =
* Sold out: mark a drink, milk, sweetener, extra or featured drink as sold out with the new Sold Out column on any spreadsheet tab, or the Sold out box under Barista → Menu. It stays on the order form, greyed out with a "Sold out" tag, but can't be picked. The tag's wording is in the block settings.
* A featured drink is sold out when its base drink, sweetener or milk is. A sold-out extra just comes off it. A drink that needs milk is sold out when every milk is.
* Orders that include something sold out since the page loaded are turned away with a message, and "Order again" skips drinks that can't be made today.
* The downloadable template has the Sold Out column.

= 2.46.0 =
* Featured drinks: taking off one of a featured drink's extras (say, the whipped cream on a Peppermint Mocha) keeps its name instead of turning it back into the base drink. The order summary, barista queue and order emails say "No Whipped Cream".

= 2.45.0 =
* Order form: the Accent and "Open" status colour settings accept any colour, not only the theme's swatches, even when the theme turns off custom colours.

= 2.44.0 =
* Order form: ASAP now sits below the quick pickup times, and nothing is picked to start with, so every customer chooses a pickup time. Placing an order without one asks them to pick a time.
* Order form: the "Pick an exact time" link shows from the start, not only after a time is chosen.

= 2.43.0 =
* Order form: the Sweetener question can show a line of help under its heading, such as "Our syrups are made in house." Type it right under the heading in the block editor, or in the block's settings under the drink labels. Leave it empty to hide it (the default).

= 2.42.5 =
* Order confirmation: the headline now reads "Got it! Your order’s in." (was "Thanks! Your order is in."). If you set your own wording in the block settings, it's kept.

= 2.42.4 =
* Order confirmation: each drink reads like the cart. The name is in bold, with the milk, syrup and extras in smaller text underneath. The customer's note for a drink now shows there too.

= 2.42.3 =
* Order form: the status step "Being made" is now "Preparing" (tracker, headline and past orders). If you set your own wording in the block settings, it's kept.

= 2.42.2 =
* Order confirmation: more space between the status steps, so "Being made" and "Ready" no longer run together on phones.

= 2.42.1 =
* Order confirmation: on phones, the status steps (Received, Accepted, Being made, Ready) stay on one line, and the status bar and drink list no longer sit indented on themes that indent lists.

= 2.42.0 =
* Order form: picking a pickup time is quicker. Tap a quick time (In 15/30/45 min), then use − and + to move it 5 minutes either way, so "35 minutes away" is two taps. Times now land on 5-minute marks (12:05, not 12:03).
* Order form: "Set a time" is now a small "Pick an exact time" link under the quick times, for orders further ahead.
* Settings: new "Earliest pickup" setting (default 10 minutes). The order form won't offer a set time sooner than this, quick times below it are hidden, and the server turns down earlier times. ASAP orders aren't affected.

= 2.41.0 =
* Order form: help text under "Note for this drink" reads "Let us know about any allergies or dietary needs." Change or clear it in the block's settings, under the drink labels.
* Order form: clearing the pickup-time help text in the block settings now hides it. It used to fall back to the default wording.

= 2.40.0 =
* Order form: on phones, featured drink descriptions show up to two lines (was one), so most read in full. Picking a card still shows its whole description.

= 2.39.0 =
* Order form: featured drink cards are now one per row on every phone, so names and descriptions stay readable. Tablets and computers show two per row (wide screens used to fit three).

= 2.38.0 =
* Menu page: in the Featured drinks table, the Show and Remove columns stay pinned to the right edge. The table is wider than most screens, so they used to sit out of sight until you scrolled sideways.

= 2.37.0 =
* Order form: the order bar at the bottom now sits on a strip in the page's own colour, so the menu no longer shows through around its buttons. The colour comes from the theme's background.
* Order form: if a tracked order disappears (for example, a barista deleted it), the headline goes back to the default instead of staying on "Being made".
* Queue: featured drinks show their base drink first on the line underneath ("Vanilla Latte" → "Caffè Latte · Oat · …"), so cards match the drink filter chips.
* Queue on phones: the tools (Select, Sound, Keep screen on, Full screen) get their own row with a word under each icon.

= 2.36.0 =
Mostly for phones, from a walkthrough of the ordering and barista flows at phone size.

Order form:
* Fix: picking "Set a time" (and then a preset) could make every pickup-time button disappear in Chrome.
* Fix: the confirmation dropped the sweetener amount ("3 pumps") after its first status update.
* Fix: a time set after midnight late in the evening ("12:15 AM" at 11:30 PM) now means tonight, not this morning.
* After picking a featured drink that still needs an answer (a milk for a latte), the form scrolls to that question and highlights it, and the order bar says what's needed ("Choose a milk") until it's answered.
* The form starts as just the menu: temperature, milk, sweetener and note appear once a drink is picked, with the right Required/Optional tags. Featured descriptions are one line on phones until picked.
* The order bar shows only the drink's name, on one line.
* Order again: a returning customer's last order appears above the menu, one Add per drink.
* Basket: identical drinks share a line with − 2 +, so two of the same is one tap. Editing that line changes both.
* The confirmation is a pickup ticket: the name and order code large, "Pickup: ASAP", and a headline that follows the order (Being made, Ready!). It no longer opens part-way down the page. Identical drinks show as "2×", and a drink that's started shows "Being made" while others wait.
* Extras a featured drink already comes with aren't repeated ("Spiked Mulled Cider", not "Spiked Mulled Cider · + Shot of bourbon"). The barista still sees them.
* The name is remembered on the device for next time. The name box capitalises words and the keyboard's Return key reads Send.
* Ticked extras show a tick. Hot / Iced buttons are 44px tall.

Barista Queue:
* Phones: Not started and In progress are one "To make" list (started drinks first, with Complete), so starting a drink no longer sends it to another tab. Tablets and larger screens keep their columns.
* Phones open in full screen until a barista turns it off.
* A strip across the queue says when the new-order sound is waiting for a tap, on every screen size.
* Drink filter chips keep their place while the queue is busy; a drink that's all made stays (dashed, at 0) until the queue empties.

Admin:
* A featured drink that isn't on the order form now says why, e.g. "Its sweetener, Chai Syrup, is hidden on the menu."

= 2.35.0 =
* Sweetener amounts. A sweetener can have a unit (pump, squeeze, tsp…), a default and a max, set in Barista → Menu or on the Sweeteners tab (new Unit, Default and Max columns). Customers then get a − / + under the sweetener, on featured and custom drinks alike, and the queue, Orders page and CSV export show it ("3 pumps Vanilla Syrup"). Leave the unit blank for a sweetener with no amount.
* Featured drinks can start at their own amount: a Sweetener Amount column on the Featured tab, or Amount in the editor. Blank uses the sweetener's default. Changing the amount keeps the featured name; changing the sweetener still makes it a custom drink.
* The downloadable template has the new columns, with examples (syrups in pumps, honey in squeezes).

= 2.34.2 =
* Fix: switching from one featured drink to another no longer carries over the first one's extras (e.g. whipped cream from a Peppermint Mocha Latte onto a Vanilla Latte), or a sweetener or milk it filled in. Extras the customer ticked themselves stay.

= 2.34.1 =
* Clearer import warning when an extra's Drinks column names a featured drink (e.g. "Peppermint Mocha Latte") instead of a drink from the Drinks tab: it now says which base drink to use. The warning for a featured drink skipped over an extra also names the drink to add and the tab to add it on.

= 2.34.0 =
* Each drink can now choose its own questions. Milk can be required, optional or not offered, a sweetener can be optional or not offered, and temperature can be hot or iced, hot only or iced only. A drink like Mulled Wine can skip all three.
* New Extras: add-ons customers can tick, like a shot of bourbon. Each extra lists the drinks it goes with, and customers only see the extras for the drink they picked. Extras show on the barista queue, the customer's order and past orders, the Orders screen and the CSV export.
* Featured drinks can come with extras already ticked, e.g. "Spiked Mulled Wine". Unticking one turns it back into the plain drink.
* Spreadsheet import: the Drinks tab takes Milk, Sweetener and Temp columns, plus a new Extras tab (Name, Active, Sort, Drinks) and an Extras column on Featured. Older workbooks with a Needs Milk column still import as before. The downloadable template is updated.
* Block-level "required" milk, sweetener or temperature no longer blocks drinks that don't ask that question.

= 2.33.1 =
* Featured drink cards show a radio button, like the other choices on the form, so it's clear they can be picked. A picked card gets a light accent fill and a stronger outline.

= 2.33.0 =
* Past orders show live status on orders that aren't finished yet: Received (or Accepted), Being made, or "1 of 3 ready". It updates while the panel is open, so a customer who placed another order can still follow the first one.
* Ready and Cancelled show for half an hour after they happen, then the tag goes away. Orders more than 12 hours old show no status.
* Works for orders placed after this update. Older past orders on a device have no status to show.

= 2.32.0 =
* New setting (Barista → Settings → Order numbers): show or hide order numbers for customers on the order form and for baristas in the Barista Queue, separately. Both stay on by default.
* With numbers hidden from customers, the confirmation, live status and past orders show name and pickup time only.
* With numbers hidden in the Barista Queue, cards show the name, search covers names only, and an order without a name goes by its first drink.
* Order numbers still show on the Orders admin page and in exports.

= 2.31.1 =
* A customer's status page keeps working if a newer order is given the same code. Codes are recycled after two days, so a clash is possible but rare.
* Order codes move to 5 characters in the unlikely case that every 4-character try clashes, instead of reusing a code.
* Faster code lookups. Database update: adds an index on the order code.
* Placing an order no longer returns the internal order ID to the customer.

= 2.31.0 =
* Barista Queue works drink by drink. Not started and In progress show a card per drink (identical drinks in one order share a card, e.g. "2× Latte"), labelled "drink 2 of 3" with a dot per drink in the order. Start and Complete each drink on its own; an order counts as started once any drink is, and complete once all are.
* The Complete column is a pickup shelf: one card per order, dashed with "1 of 3 ready" until every drink is done, then Complete. Reopen puts its finished drinks back in progress.
* Cancel, "Got it" and Select still work on whole orders. Undo puts every drink back exactly, including after a cancel.
* Customers see "1 of 3 drinks ready" and a Ready tag on finished drinks while the rest are being made.
* Database update: each drink gets its own status. Drinks already in the queue take their order's status, so nothing moves.

= 2.30.1 =
* Order form: Open · Break · Closed now updates within about 15 seconds on a page that is already open (it was once a minute), and re-checks straight away when a customer comes back to the tab or app, uses the back button, comes back online or taps the page. iPhone and iPad browsers often paused the old check.

= 2.30.0 =
* Barista Queue: on phones and tablets, Open · Break · Closed folds into a glass pill showing the current state, so it shares a line with the other buttons. Tap it to open all three in a glass capsule; pick one, tap elsewhere or press Esc to fold it again. Wider screens keep all three showing.

= 2.29.0 =
* Barista Queue: search folds to an icon, and the drink chips sit on the same line between it and Sort. Tap the icon to search; it folds away again when left empty, or press Esc. On phones the chips keep their own line below.

= 2.28.0 =
* Barista Queue: Full screen button. The queue fills the screen, the page behind it stops scrolling either way, and each column scrolls on its own with its title kept in view. Safari on iPad and desktop browsers also hide their bars; Brave and Chrome on iPad keep their address bar. Remembered on each device; tap Full screen again to leave.

= 2.27.1 =
* Barista Queue: the new-order sound now plays on iPhone and iPad (Safari, Brave, Chrome) when the device is in silent mode, and wakes up again after the screen locks or the tab is in the background. If iOS still needs a tap, the Sound button says "Tap for sound" as soon as you return, not after an order is missed. Silent mode needs iOS/iPadOS 17 or later.

= 2.27.0 =
* Barista Queue: Select mode. Tap Select, tick orders (or Select all), then Archive (with Undo) or Delete (two taps, permanent). Start, Complete and dragging pause while selecting. Barista → Settings → "Let baristas delete orders from the Barista Queue" (on by default) controls whether Delete is offered.

= 2.26.0 =
* Three ordering states instead of on/off: Taking orders, Taking a break and Closed. Switch between them from the Barista Queue (Open · Break · Closed) or Barista → Settings.
* Barista → Settings → What customers see: the status text for each state, plus a message for a break and for closed. On a break the order form shows an amber dot; closed shows grey. A site that was paused before this update starts on Break, with its paused message as the break message.
* The order form's "Open" and "Paused" texts moved from the block settings to Barista → Settings.

= 2.25.0 =
* Past orders, redesigned: one row per drink with its own Add button, plus "Add all" for orders of several drinks. Adding keeps you where you are (the button confirms and the order count updates) instead of jumping to checkout. Drinks no longer on the menu are marked "Not on the menu". Lists in the order form now line up on themes that indent lists.
* When an order is ready, the browser tab title starts with "Ready!", so customers who've switched tabs can see it.

= 2.24.0 =
* With new order alerts on, the customer's order tracker adds an "Accepted" step: Received → Accepted → Being made → Ready. It lights up once a barista acknowledges the order (or starts it). With alerts off, the tracker stays at three steps. The label is editable in the block.

= 2.23.0 =
* New order alerts (Barista → Settings): when on, each new order is highlighted in the Barista Queue with a "New order · Got it" strip and the sound repeats (every 30 seconds by default) until a barista taps the order, starts it or cancels it. Acknowledging on one device stops the alert on all of them. On phones, the Not started tab pulses too. Off by default; orders placed before this update count as already seen.

= 2.22.0 =
* The plugin is now "barista-orders": folder, main file (barista-orders.php), text domain and download (barista-orders.zip). Leftover code and notes from the plugin's 1.x version are gone. Pages, menu, orders and settings are unaffected.
* Moving from the previous plugin folder: deactivate the old copy, upload and activate this one, then delete the old copy. Keep "Delete all orders and the menu when the plugin is deleted" (Barista → Settings → Uninstall) unticked while you do.

= 2.21.0 =
* The paused notice now matches the "Open and taking orders" line: the same dot (grey and still) and small status text ("Paused"), with your paused message beneath in a card. The red pause icon is gone. The "Paused" label is editable in the block.

= 2.20.0 =
* While ordering is paused, the order form stays on the page, greyed out and frozen under your paused message, so customers can still see the menu. Pausing mid-visit freezes the form in place without losing their choices or basket, and reopening brings it straight back. The "Add to order" bar is hidden while paused, and customers viewing their order confirmation aren't shown the notice.

= 2.19.0 =
* Choose the colour of the "Open and taking orders" dot in the order form block's Styles tab ("Open" status). The picker includes your theme's colours; a theme colour stays linked to the theme, so it follows if the theme's palette changes. Leave it empty for the default green.

= 2.18.0 =
* ASAP orders get a grace period before they count as late (Barista → Settings → ASAP orders, 5 minutes by default). The Barista Queue shows "ASAP" in place of a pickup time, counts down the grace period, and still sorts ASAP orders by when they were placed.
* Orders remember whether they were ASAP: shown in Barista → Orders and as a new ASAP column in the CSV export. Orders placed before this update show their time as before.

= 2.17.0 =
* Help text under "When would you like it?": "On your way? Pick when you'll arrive so your drink is fresh when you get here." Edit it (or clear it to hide it) in the block's Pickup time settings.

= 2.16.0 =
* Pickup time reworded for customers who are already at the café or on their way: "When would you like it?" with ASAP (no clock time) across the top, then In 15 / 30 / 45 min and Set a time in an even grid (2×2 on phones, one row on wider screens). The summary bar and confirmation say "ASAP" for ASAP orders. Labels you've customised in the block keep your wording.

= 2.15.0 =
* Order form: Past orders. Each device remembers its last 5 orders (no account needed). Open Past orders and tap Add to order to put those drinks in the basket. Drinks are checked against today's menu first: anything no longer offered is skipped with a note, featured names are kept only while they still match, and the 12-drink limit applies. Customers can clear the list; it's saved on their device only.

= 2.14.1 =
* Better contrast on themes whose text is a soft grey: secondary text (descriptions, tags, the open line, queue details) is now at least 4.5:1. Featured drink cards no longer add a second grey fill, and completed queue orders are no longer faded.

= 2.14.0 =
* Barista → Settings → New order sound: pick or upload a sound from the Media Library (MP3 recommended), preview it with Play, or go back to the built-in chime. Sounds longer than 10 seconds are cut off. If the file can't be played, the queue falls back to the chime.

= 2.13.0 =
* Order form: a quiet "Open and taking orders" line with a softly pulsing green dot. It re-checks every minute and when the customer comes back to the tab; if ordering is paused meanwhile it turns grey and reads "Paused · not taking new orders" without throwing them out of the form. Both texts are editable. The pulse is off for visitors who prefer reduced motion.

= 2.12.0 =
* The order limit (Barista → Settings) now counts per browser instead of per network, so customers on the café Wi-Fi each get their own limit. A ceiling of 5× the setting (at least 50) per network per 10 minutes still stops flooding. Requests without a browser ID are limited per network as before.
* Barista Queue: sound is on by default. Browsers need one tap before they'll play sound, so until then the Sound button reads "Tap for sound"; any tap on the page unlocks it. Turning sound off is remembered on that device.

= 2.11.0 =
* Barista Queue: completed orders fold down to their header (name, code, drinks count, when placed, pickup time). Tap the header, or press Enter, to see the drinks and Reopen; tap again to fold it. Open cards stay open while the queue refreshes. Dragging a card still works.

= 2.10.0 =
* Barista → Menu → Clear menu…: removes every drink, milk, sweetener and featured drink after a confirmation that lists what goes. Offers to turn off the hourly Google Sheets re-import (which would refill it). Undo puts everything back, including the re-import setting.

= 2.9.0 =
* "Syrups" is now "Sweeteners" throughout: the template's tab and Featured column, the Menu page, import messages and the order form's default label ("Sweetener"). Workbooks with a Syrups tab or Syrup column still import.
* Import warnings name tabs the way your workbook does.
* Drink text only mentions temperature when it's iced ("Iced Vanilla Latte"); hot drinks read plainly. The Barista Queue still tags both.
* The template matches the current menu (Caffè Latte, Earl Grey Tea, Chai Concentrate).
* A featured drink only gets its base drink in brackets when its name gives no hint of it: "Vanilla Latte" (made with Caffè Latte) and "Chai Latte" stay as they are; "London Fog (Earl Grey Tea)" keeps the hint.

= 2.8.0 =
* After a featured drink is picked, the divider reads "Customize your drink" (editable) until the pick is cleared or a new drink is started.
* Temperature starts on Hot and always has an answer, so it's shown as required and no longer has a Required toggle in the block settings.

= 2.7.0 =
* Tap a picked featured drink again to take it back: it clears the drink, syrup and milk it filled in (unless you've changed them) and opens the full form. Temperature and the note stay.
* "Iced? Yes / No" is now "Temperature: Hot / Iced". Orders, the queue and the CSV are unchanged. Labels you've customised in the block keep your wording.
* "Or build your own" is now a divider between the featured drinks and the full menu.

= 2.6.0 =
* Picking a featured drink folds the Drink and Syrup questions down to what it chose, with a Change button to customise either one. Iced, Milk and the note stay open. The label is editable ("Change" button on a filled-in choice).

= 2.5.0 =
* Featured drinks: quick-pick cards at the top of the order form that fill in the drink, syrup and milk. Edit them under Barista → Menu or import them from a Featured tab. Changing the drink or syrup turns a featured drink back into a custom one.
* Orders record the featured drink; it shows in the Barista Queue, Barista → Orders, the customer's confirmation and the CSV export (new Featured column).
* Import from a workbook with Drinks, Milks, Syrups (or Sweeteners) and Featured tabs, from a Google Sheet link or an uploaded .xlsx file. Featured rows that name something not on the menu are skipped with a warning in the preview.
* Downloadable menu template (.xlsx) on the Menu page.

= 2.4.0 =
* Barista → Settings: default sort (pickup / arrival time by default) and default drink filter for the Barista Queue. Devices keep their own choice until these defaults change.

= 2.3.0 =
* Barista Queue cards redesigned around the drink: name and pickup time up top, each drink large with an Iced/Hot tag, milk and syrup below, notes highlighted, identical drinks grouped (2×), and when the order was placed.
* Search by name or order code, sort by pickup time / order placed / name, and drink chips with counts to filter (and dim other drinks) for batching. Choices are remembered on each device.
* More compact toolbar on phones.

= 2.2.1 =
* The customer's confirmation is remembered across a refresh and after closing the tab: it shows the full order (name, pickup time, drinks) and live status. It's forgotten 30 minutes after the order is ready, after 12 hours, or when the customer taps "Place another order".

= 2.2.0 =
* Archive orders: they stay in Barista → Orders (Archived view) and the CSV export, but leave the Barista Queue. Archive or restore single orders from their row.
* Archive or delete in bulk: completed and cancelled, everything not yet archived, or (delete only) the archive.
* Customer status pages stop checking once their order is deleted.

= 2.1.0 =
* Drag and drop orders between columns in the Barista Queue: mouse, touch (press and hold) and pencil. On phones, drop onto the status tabs.

= 2.0.0 =
* Orders are stored in WordPress.
* New Barista Queue block with live updates, statuses, undo, chime, keep-screen-on and pause ordering. Layouts for phone, iPad mini and desktop.
* Customers see live order status on the confirmation.
* Menu managed in WP admin, with Google Sheet and CSV import.
* Barista → Orders history with CSV export.
* Pickup time is sent as an exact moment, so it's right even if the site time zone differs from the customer's phone.
* Per-device order rate limit.

= 1.2.0 =
* Drinks marked as needing milk in the Options table require a milk ("None" is hidden). Set the column in Settings → Barista Orders.
* Edit a drink that's already in the basket.
* Pickup choices are now Now / In 15 / 30 / 45 min / Set time.

= 1.1.0 =
* Multi-drink orders with a basket; pickup time and name are set once at checkout.
* New ordering-app layout: grouped sections, Required/Optional tags, option rows, sticky order bar.
* Form colours, corners and button font come from the active theme.
* Optional Order ID column setting.

= 1.0.0 =
* First release.

== Developer hooks ==

* barista_order_created (action): ( int $order_id, array $order ) after an order is stored.
* barista_order_status_changed (action): ( int $order_id, string $status, array $order ).
* barista_orders_archived / barista_orders_deleted (actions): ( string $scope, int $count ) after bulk archive or delete.

== Development ==

npm install
npm run build        # compiles src/ into build/ (build/ is what WordPress loads)
npm run plugin-zip   # makes barista-orders.zip for upload
