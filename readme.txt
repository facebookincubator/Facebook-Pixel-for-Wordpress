=== Meta pixel for WordPress ===
Contributors: facebook
Tags: Facebook, Meta, Conversions API, Pixel, Meta Ads
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 5.2.2
License: GPLv2
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Grow your business with Meta for WordPress!

== Description ==
This plugin will install a Meta Pixel for your page so you can capture the actions people take when they interact with your page, such as Lead, ViewContent, AddToCart, InitiateCheckout and Purchase events. It also includes support for the Conversions API.

You’ll be able to see when customers took an action after seeing your ad on Facebook and Instagram, which can help you with retargeting. And when you use the Conversions API alongside the Pixel, it creates a more reliable connection that helps the delivery system decrease your costs. [Learn More](https://www.facebook.com/business/learn/facebook-ads-pixel)

The Conversions API is designed to create a direct connection between your marketing data and the Meta systems, which help optimise ad targeting, decrease cost per action and measure results across Meta technologies. [Learn More](https://www.facebook.com/business/help/2041148702652965?id=818859032317965)

You can find more information about our Privacy Policy [here](https://www.facebook.com/privacy/policy/?entry_point=data_policy_redirect&entry=0).

== Installation ==
__To install from your WordPress site__ <br />
1. Log in to your WordPress dashboard, navigate to the Plugins menu and click Add New. <br />
2. In the search field, type 'Facebook for WordPress' and click 'Search Plugins'. Select the plugin authored by 'Facebook'. You can install it by simply clicking 'Install Now'. <br />

__To download and install plugin from Facebook Events Manager__ <br />
[Facebook Help Page](https://www.facebook.com/business/help/881403525362441) <br />

__Configure plugin for first use__ <br />
After plugin installed: <br />
1. Go to settings page of the plugin. <br />
2. Click Get Started. <br />
3. Complete the Facebook Business Extension flow. <br />
4. Agree to share your access token with your site. <br />

== Frequently Asked Questions ==
= Where can I find more information on Facebook Pixel? =
You can find more information on the [Facebook Pixel](https://www.facebook.com/business/learn/facebook-ads-pixel).

= Where can I find more information on Conversions API? =
You can find more information on the [Conversions API](https://www.facebook.com/business/help/2041148702652965).

= Where can I find more information on Facebook for WordPress plugin? =
You can refer to [this page](https://www.facebook.com/business/help/881403525362441?helpref=faq_content)

= Where can I find support? =
If you get stuck, or have any questions, you can ask for help in the [Facebook for WordPress plugin forum](https://wordpress.org/support/plugin/official-facebook-pixel).

= I am a developer. Can I help improve the plugin? =
Of course! This plugin is open sourced on the Facebook Incubator GitHub. You can find the code and contribution instructions in the [plugin repository](https://github.com/facebookincubator/Facebook-Pixel-for-WordPress).

== Changelog ==

= 5.3.0 - 2026-12-14 =
* Fix - Normalize array input wpforms by @ukilla in #172
* Dev - Release workflow fixes: changelog gen, auto-build, set-stable-tag lookup, build/ packaging by @vahidkay-meta in #175
* Dev - Refactor: clean up signals <-> plugin integration intersection by @vahidkay-meta in #171
* Dev - Convert Contact Form 7 to injected-Signals instance with synchronous CAPI send by @vahidkay-meta in #168
* Dev - Add missing GPLv2 copyright headers to project source files by @vahidkay-meta in #177
* Dev - Add Playwright E2E tests for Pixel/CAPI event flows by @vahidkay-meta in #167
* Fix - Respect signal hold in visitor CAPI paths by @vahidkay-meta in #180
* Add - Add CookieYes & Complianz Signals guides and handle delayed Pixel loading by @iodic in #183
* Tweak - Clarify custom-event support scope in the WordPress CookieYes and Complianz guides by @iodic in #188
* Fix - Fix withdrawal during release by @ukilla in #184
* Add - Tag pixel agent with _c when the page is served from cache by @vahidkay-meta in #178
* Dev - Post each PR build link as a new comment by @vahidkay-meta in #189
* Dev - Fix Prepare New Release failing to start and Chrome 159 E2E failure by @vahidkay-meta in #207

[See changelog for all versions](https://raw.githubusercontent.com/facebookincubator/Facebook-Pixel-for-Wordpress/refs/heads/main/changelog.txt).

== Upgrade Notice ==
By upgrading to latest version you will have support for PHP7.4, and are unblocked to upgrade from 3.x versions.
