# Barista Orders

A WordPress plugin for running a coffee bar at home: a party, a brunch, friends staying for the weekend. Guests order drinks from their phones and pick a pickup time. Whoever is making the drinks works from a live queue on a phone or tablet. Everything runs inside WordPress, with no outside service or app.

> **This isn't a point-of-sale system.** It has no prices, payments, receipts, tax or staff accounts, and it isn't built or tested for a real café or any business. Use it for hosting, not for selling.

It adds two blocks:

- **Barista Order Form**, for guests. Add one or more drinks, choose a pickup time, give a name, and watch the order go from Received to Preparing to Ready.
- **Barista Queue**, for whoever is making the drinks. One card per drink, sorted by pickup time, with a pickup shelf that groups each order back together. It has a new-order chime and an Open · Break · Closed switch for ordering.

You manage the menu in WP admin, or import it from a Google Sheet, an Excel workbook or a CSV file. A menu template is in [`templates/`](templates/).

[`readme.txt`](readme.txt) has the full feature list, setup steps and changelog.

## Requirements

- WordPress 6.5 or later
- PHP 7.4 or later

## Install

Download `barista-orders.zip` from the latest [release](../../releases), then in WordPress go to Plugins → Add New → Upload Plugin.

Don't use GitHub's **Download ZIP** button. That gives you the source without the compiled blocks, so the plugin won't load.

## Build from source

You need Node.js 20 or later.

```bash
npm install
npm run build
```

`npm run start` rebuilds the blocks when you change a file in `src/`. `npm run plugin-zip` makes an installable `barista-orders.zip`.

To run a local WordPress with the plugin active, use [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) (it needs Docker):

```bash
npx @wordpress/env start
```

## Project layout

- `barista-orders.php`: plugin entry point
- `includes/`: PHP for install, menu, orders, REST API, admin pages and block registration
- `admin/`: scripts and styles for the WP admin pages
- `src/`: block source (`order-form`, `barista-queue`), compiled into `build/`
- `templates/`: the menu import template

## License

GPL-2.0-or-later. See [LICENSE.md](LICENSE.md).
