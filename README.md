# Growth Contour for PrestaShop

Connects a PrestaShop store to the Growth Contour system: orders, statuses, abandoned carts, order source, catalog, reviews and customers.

- **Module version:** 2.8.0
- **PrestaShop:** 1.7.7 – 1.7.8, 8.x, 9.x
- **PHP:** the version required by your PrestaShop, with the curl, gd and mbstring extensions
- **Interface languages:** English, Ukrainian, German, Spanish, French, Italian, Polish, Dutch, Portuguese, Japanese, Korean, Chinese

## Features

| Area | What it does |
| --- | --- |
| Orders | New orders and every status change are sent to the system, with the order source (UTM, gclid, fbclid). The transfer starts after the customer receives the page, so it does not slow down the checkout |
| Order queue | If the system is not available, the order waits in the queue and is sent again automatically |
| Statuses | The system changes the status of the shop order by the status map |
| Payment, tracking numbers, serial numbers | The system sends the payment state, the tracking number with the parcel state and the serial numbers (IMEI, VIN) of the sold products. The tracking number is written to the PrestaShop order |
| Abandoned carts | Sent to the system; the customer restores the cart by a link |
| Categories | Tree, names, descriptions, SEO, images, order |
| Features | System attributes become PrestaShop features; short values are shared and work in filters |
| Products | Texts in all languages, SEO, price, stock, brand, SKU, EAN, weight, categories, features, images |
| Combinations | System variants become combinations with their own SKU, EAN, price, weight and stock |
| Options | Options with values are multiplied into combinations; options without values become customization fields |
| Reviews | Two-way, with moderation; needs the official Product Comments module (`productcomments`) |
| Customers | Names, contacts, newsletter consent, addresses. Passwords are never transferred |
| Import into the system | The catalog of the shop, combinations included, can be imported from the system interface |
| Multistore | Catalog data is written to all enabled shops |

## Installation

1. Copy the files into the folder `modules/growthcontour` of the shop. The folder name must be exactly `growthcontour`.
2. Back office → Modules → Module Manager → find "Growth Contour" → Install.
3. Open the module settings, tab **Settings**:
   - tick **Module enabled**;
   - enter the **System address**, the **System API key** and the **Integration ID** from the system: Settings → Integrations → your shop.
4. In the system, on the page of the integration, enter the **Module address** and the **Module access key** shown in the module.
5. Press **Save**, then **Check connection**.

## Updating

Replace the files in `modules/growthcontour` and press **Upgrade** in the Module Manager.

- From 2.5.0: the upgrade creates the table of payment, tracking and serial numbers and adds the module to the order pages.
- From 2.4.0: the upgrade creates the table of the order queue.
- From 2.3.0: the upgrade also creates the tables of the catalog exchange. All catalog sections are off after the upgrade, nothing changes in the shop until you enable them.

## Catalog exchange

Tab **Catalog**. For every section choose:

- **Exchange** – whether the section accepts data from the system;
- **Matching** – how to find the existing shop record: saved links, SKU, name, email or the same ID;
- **Create new** and **Update existing**;
- **Missing from the system** – what to do with records received earlier that are no longer in the system. It runs only after a full exchange without errors;
- **Full exchange** – an additional schedule. The system sends changes by itself within minutes.

**Fields to update in existing products** limits what the exchange may change in a product that already exists. New products and "Full overwrite" receive all data.

Recommended first run: enable Categories, Features and Products with "Create new" and "Update existing", tick the fields, save, and press Start for each section in this order.

### Prices and tax

PrestaShop stores prices without tax. If the prices in the system include tax, tick **Prices in the system include tax** and choose the **Tax rule for new products**.

### Images

Images are downloaded through a queue, so a large catalog does not hit the time limit of the hosting. The queue is processed during the exchange, every 10 minutes when the system calls the module, by the scheduler, and while the Catalog tab is open. Files are downloaded only from the system address given in the settings.

### Combinations

A product can have up to 1000 combinations. A variant switched off in the system has no combination in the shop. An optional option gets the value "—" (nothing chosen).

### Scheduler

Needed for the column "Full exchange"; it also sends the orders waiting in the queue. Add the address from the field **Scheduler address** to the hosting cron, every 5 minutes. The address contains the access key: do not publish it.

## Files

| Path | Purpose |
| --- | --- |
| `growthcontour.php` | Module class, settings page |
| `classes/GcClient.php` | Requests to the system, log |
| `classes/GcOrders.php`, `GcCarts.php` | Orders, statuses, abandoned carts |
| `classes/GcOrderInfo.php` | Payment, tracking and serial numbers from the system |
| `classes/GcSync.php` | Exchange jobs, links between system and shop IDs, languages |
| `classes/GcCategories.php`, `GcFeatures.php`, `GcProducts.php`, `GcVariants.php`, `GcImages.php` | Catalog |
| `classes/GcReviews.php`, `GcCustomers.php` | Reviews, customers |
| `classes/GcExport.php` | Export of the shop catalog to the system |
| `classes/GcAdmin.php`, `views/` | Catalog tab |
| `controllers/front/api.php` | Address called by the system |
| `controllers/front/cron.php`, `restore.php` | Scheduler, cart restore |
| `upgrade/`, `translations/` | Upgrade scripts, languages |

## Log

Tab **Log** shows the last exchange events. The file is `var/logs/growthcontour.log`.

## Payment, tracking and serial numbers

Turn on the sending of order changes to the site in the settings of the integration in the system. The tracking number appears in the shipping of the order. The payment state, the parcel state and the serial numbers are shown on the order page in the back office. In the module, tab **Orders**, choose which of them the customer sees in the account. Nothing is shown to the customer until it is ticked.

A tracking number entered in the shop by hand is replaced only when the system has its own tracking number for the order.

## Order queue

A new order is written to the table `growthcontour_outbox` first and sent after the page is returned to the customer. If the system does not answer, the order is sent again after 5, 10, 20 minutes and so on, up to 12 hours between attempts, 40 attempts in total. The queue is processed when the system calls the module, by the scheduler and after every successful transfer.

An order rejected because of its data (HTTP 400, 413, 422) is not repeated. Its number is shown on the **Orders** tab and the reason is in the log. Correct the order and send it again by its number.

## Common errors

| What you see | Reason and solution |
| --- | --- |
| HTTP 401 in the log of the module | The system does not accept the access key of the module. Create a new key in the system and save it in the module |
| HTTP 401 when the system calls the site | The key in the integration differs from the key shown in the module, or the hosting removes the header `Authorization` |
| HTTP 403 "sync is disabled" | The section is off in the module. Turn it on and press Save |
| HTTP 404 when the system calls the site | Wrong module address, or the folder of the module is not named `growthcontour` |
| HTTP 0 | No connection: DNS, firewall, Cloudflare or SSL. Ask the hosting to allow requests to the address of the system |
| HTTP 422 for an order | The system rejected the data of the order. The reason is in the log |

## Change log

### 2.8.0

- All orders of the shop are sent to the system, not only the last 500: progress, pause, resume. The page can be closed, the rest is sent in the background.
- Only orders that are visible in the order list of the shop are sent. PrestaShop does not show orders without a delivery address or a country, and before they got into the system.
- The system can compare the orders of the shop with its own and ask for the missing ones.

### 2.7.0

- Nova Poshta delivery in orders: region, city, branch or parcel locker. The module reads the data of the delivery module installed in the shop and does not depend on its name. If the city and the branch are not found, the reason is written to the log.
- Spaces around names and addresses are removed. An address of only spaces is sent as empty.

### 2.6.0

- Payment state, tracking numbers and serial numbers from the system on the order page, for the administrator and the customer. The tracking number is written to the order.

### 2.5.0

- Order queue: no order is lost while the system is not available, and the checkout does not wait for the system.
- "Send the last 500 orders" puts the orders into the queue and is no longer limited by the page time.
- The state of the queue is shown on the Orders tab.

### 2.4.0

- Catalog exchange: categories, features, products with combinations, images, stock, reviews, customers.
- Import of the shop catalog, combinations included, into the system.
- Catalog tab: settings of the sections, start, progress, resume, cancel, clearing of a section.
- Scheduler address.
- The exchange works while the shop is in maintenance mode.
- 12 interface languages.

### 2.3.0

- Orders, statuses, order source, abandoned carts.
