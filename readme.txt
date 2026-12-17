=== MarketingBase ===
Contributors: marketingbaseapp
Tags: analytics, conversion tracking, attribution, pixel, woocommerce
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WordPress site or WooCommerce store to MarketingBase in one click: the pixel on every page, orders matched to your ads, no code to copy.

== Description ==

MarketingBase is a marketing platform for small businesses, early-stage startups and agencies: ads on Google, Meta, TikTok, LinkedIn, Snapchat and Pinterest in one place, with conversion tracking and attribution. This plugin connects a WordPress site to it.

**What it does**

* Adds the MarketingBase Universal Pixel to every page of your site, in the `<head>`, in the shape front-end optimizers and Cloudflare leave alone.
* Connects in one click: sign in to MarketingBase or create a free account, approve, and the pixel key is configured for you. No code to copy.
* **WooCommerce events:** product views, add to cart, checkout started and searches are tracked with no tagging. Purchases are taken from the store's orders, not from the browser, so a sale is counted once.
* **WooCommerce:** when WooCommerce is installed, connecting also turns on order tracking. Orders sync to MarketingBase with their revenue and are matched to the ad clicks that brought them, and checkout keeps the click IDs and UTM parameters on each order.
* Reports a periodic health signal so your site shows as connected in MarketingBase.
* Lets MarketingBase save blog drafts on your site when you ask it to write one. Drafts only; a draft is published only when you ask.
* **AI shopping agents:** recognises ChatGPT's agent and Google's agent when they prove who they are (a signature made with the key the agent publishes, or for Google's agent, its published addresses), marks the orders they place, and keeps their visits out of the conversions sent to your ad platforms. Optionally, verified agents skip the checkout CAPTCHA of Simple Cloudflare Turnstile, reCAPTCHA for WooCommerce or hCaptcha; anything that only claims to be an agent still gets the CAPTCHA.
* Disconnect at any time from the plugin settings.

**You will need a MarketingBase account.** The Free plan needs no card, and you can create the account during the connect flow.

== External services ==

This plugin connects to MarketingBase, a third-party marketing analytics and advertising service, to function. Using the plugin requires connecting your site to a MarketingBase account.

The plugin communicates with the following MarketingBase services:

1. **MarketingBase web app (`www.marketingbase.app`)**: when you click **Connect**, your browser is sent to the MarketingBase authorize page to sign in (or create an account) and approve the connection. Your site's URL is included so it can be linked to your workspace, and the email address of your WordPress user is included so the sign-in box starts with it filled in (you still confirm it through a link MarketingBase emails you).

2. **MarketingBase API (`api.marketingbase.app`)**: after you approve, the plugin exchanges a one-time authorization code for your pixel key and a connection token. It then sends an hourly health "heartbeat" with your site URL, this plugin's version and your WordPress version, and notifies this service when you disconnect. When WooCommerce is installed, the plugin creates a WooCommerce REST API key and sends it to this service, which uses it to import orders and to register order webhooks on your store.

3. **MarketingBase pixel host (`pixel.marketingbase.app`)**: the pixel loader script (`/pixel/<your-pixel-key>.js`) is loaded by visitors' browsers on your site's pages, and the pixel sends its measurements to the same host. It runs only after you connect the site. On behalf of your MarketingBase account it records: the pages visitors view; on a WooCommerce store, product views, items added to the cart, checkout started and searches, with the product's id, name, category and price; the advertising click identifiers and campaign (UTM) parameters in the address of the page a visitor arrives on; and the visitor's IP address and browser details. At checkout it sends a one-way (SHA-256) hash of the customer's email address, made in the browser; the address itself is not sent by the pixel. The pixel reads the visitor's choice from your site's consent manager, if you use one, and sends it with every event. With every event it also sends a yes/no saying whether the visitor is logged in to your WordPress site (no user name, email or id); you can turn this off with the `marketingbase_send_signed_in` filter.

**Stored in the visitor's browser on a WooCommerce store:** for the length of the browser session, the click identifiers, campaign parameters, landing page and referrer of the visit are kept in sessionStorage and in a session cookie named `mb_attr`. When an order is placed they are saved on the order as `_marketingbase_` order meta.

**WooCommerce orders:** with order tracking on, MarketingBase reads your orders (including customer and billing details) through the WooCommerce REST API key the plugin creates, to report sales and match them to advertising.

The plugin suggests wording covering the above for your privacy policy, under Settings → Privacy → Policy guide.

**AI shopping agents:** when a visitor presents an AI agent's signature, the plugin checks it against the public keys that agent publishes, and for a visitor whose browser says it is Google's agent, against the addresses Google publishes for it. It downloads those public files from:

4. **OpenAI (`chatgpt.com`)**: the ChatGPT agent's public keys, at `https://chatgpt.com/.well-known/http-message-signatures-directory`. Fetched only when a visitor presents a ChatGPT signature, at most once an hour. Nothing about your site or your visitors is sent; it is a plain download. OpenAI's terms: https://openai.com/policies/terms-of-use/ and privacy policy: https://openai.com/policies/privacy-policy/
5. **Google (`agent.bot.goog` and `developers.google.com`)**: Google's agent's public keys, at `https://agent.bot.goog/.well-known/http-message-signatures-directory`, and the address ranges Google publishes for it, at `https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json`. Fetched only when a visitor presents a Google signature or says it is Google's agent, at most once an hour for the keys and once a day for the addresses. Nothing about your site or your visitors is sent. Google's terms: https://policies.google.com/terms and privacy policy: https://policies.google.com/privacy

A verified agent's browser gets a cookie named `marketingbase_agent` for 30 minutes, holding only which agent it is, signed with your site's secret keys so it cannot be made by anyone else. Orders it places are saved with `_marketingbase_ai_agent` order meta.

MarketingBase may also call this site, at `/wp-json/marketingbase/v1/`, to save or publish a blog draft you asked it to write. Each request is signed with a key derived from your connection token, is valid for five minutes, and can act only on posts this plugin created.

Data handling by MarketingBase is governed by its terms and privacy policy:

* Terms of Service: https://www.marketingbase.app/tos
* Privacy Policy: https://www.marketingbase.app/privacy

== Installation ==

1. In WordPress, go to **Plugins → Add New Plugin** and search for "MarketingBase".
2. Click **Install Now**, then **Activate**.
3. Go to **Settings → MarketingBase** and click **Connect to MarketingBase**.
4. Sign in or create a free account, choose your workspace, and approve. You are returned to your site with the pixel live, and with order tracking on if WooCommerce is installed.

== Frequently Asked Questions ==

= Do I need a MarketingBase account first? =

No. You can create a free account during the connect flow. Account creation happens on the MarketingBase site; the plugin never handles your password.

= Where does the pixel get added? =

The plugin prints the Universal Pixel loader tag into your site's `<head>` on every page, as an external script with `async` and `data-cfasync="false"`, which is the shape optimizer plugins and Cloudflare Rocket Loader leave alone.

= What does order tracking change on my store? =

It creates a WooCommerce REST API key named "MarketingBase" (WooCommerce → Settings → Advanced → REST API), which MarketingBase uses to import orders and to register four order webhooks named "MarketingBase order.created" and so on. It also adds hidden fields to checkout so each order keeps the click IDs and UTM parameters of the visit. Turning order tracking off removes the key.

= I had the plugin under its old name, LinkClicks Universal Pixel. What happens? =

Activating this plugin takes over the connection, deactivates the old plugin so the pixel is not added twice, and keeps your settings. You can delete the old plugin.

= How do I see my analytics? =

Open MarketingBase (there is an "Open MarketingBase" button on the plugin settings page after connecting) and sign in with the same method you used to connect.

= Can AI shopping agents buy on my store? =

ChatGPT's agent and Google's agent browse a store in a real browser and can check out for their user, who confirms the purchase. A CAPTCHA at checkout stops them as surely as it stops bots. Under Settings → MarketingBase → AI shopping agents you can let agents that prove who they are skip the CAPTCHA (Simple Cloudflare Turnstile, reCAPTCHA for WooCommerce and hCaptcha are supported). The same section shows how many verified agent visits, orders and sales your store had in the last 30 days.

= Can a scraper pretend to be an AI agent? =

It can put "ChatGPT" in its user agent, and the plugin ignores that. An agent counts only with a signature made by the key the agent publishes, or, for Google's agent, a visit from the addresses Google publishes for it. Not every agent signs every visit: when one does not prove itself, your store treats it like any other visitor. Other plugins can ask `marketingbase_verified_agent()`, and you can add agents with the `marketingbase_trusted_agents` filter. A firewall in front of your site, such as Cloudflare's bot settings, can still block agents before they reach WordPress.

= How do I remove the pixel? =

Click **Disconnect** on the plugin settings page, or deactivate or delete the plugin. Deleting the plugin removes all stored connection data and the WooCommerce API key it created.

== Changelog ==

= 1.1.0 =
* AI shopping agents. ChatGPT's agent and Google's agent are recognised when they prove who they are: a Web Bot Auth signature made with the agent's published key, or, for Google's agent, its published addresses. A user agent alone never counts.
* Orders placed by a verified agent are marked with the agent that placed it, and the agent's visits are kept out of the conversions sent to your ad platforms.
* New setting: let verified AI shopping agents skip the CAPTCHA (Simple Cloudflare Turnstile, reCAPTCHA for WooCommerce, hCaptcha). Off until you turn it on.
* Settings → MarketingBase shows verified agent visits, orders and sales for the last 30 days.

= 1.0.2 =
* The pixel now knows whether a visitor is logged in to your site, so MarketingBase Insights can show logged-in visitors apart from everyone else. Only a yes or no is sent, never who the person is. To turn it off, return false from the `marketingbase_send_signed_in` filter.

= 1.0.1 =
* Installed WooCommerce after connecting? Order tracking now turns on by itself when WooCommerce is activated, and a notice says so. If you turned order tracking off yourself, it stays off.
* The site tells MarketingBase whether WooCommerce is active, so the app can say "No WooCommerce" instead of just "Off".
* Disconnecting in the MarketingBase app now shows here too. Removing the site stops the pixel and removes the WooCommerce API key MarketingBase used; disconnecting only the store turns order tracking off. The settings page checks with MarketingBase when it opens, so it is up to date as soon as you look, and a notice says what changed.

= 1.0.0 =
* First release.
* One-click connect: sign in to MarketingBase, approve, and the Universal Pixel is on every page. Your site gets a pixel of its own, named after it.
* WooCommerce order tracking, turned on by the same connect: orders sync with their revenue and are matched to the ad clicks that brought them. Checkout keeps the click IDs, UTM parameters, landing page and referrer on each order, on the classic and the block checkout.
* WooCommerce shopping events: product views, add to cart, checkout started and searches, with no tagging. Purchases come from the store's orders, so a sale is counted once.
* At checkout the customer is identified to the pixel by a hash of their email, made in the browser; the address itself is not sent.
* Blog drafts: MarketingBase can save a draft you asked it to write, and publish it when you ask.
* Health heartbeat, and disconnect at any time.
