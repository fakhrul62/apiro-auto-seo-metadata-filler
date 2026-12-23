=== Apiro Auto SEO Metadata Filler ===
Contributors: fakhrulalam16
Tags: yoast, seo, meta description, bulk edit, ai
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fills empty Yoast SEO titles, meta descriptions and focus keyphrases, one by one or in bulk. Your own text is never overwritten.

== Description ==

Every published page should have a title and description for search results. On a site with hundreds of posts, writing them all by hand rarely happens. This plugin fills the empty Yoast SEO fields for you and leaves the ones you wrote alone.

= What it does =

* **Shows what is missing.** See how many published items have an SEO title, meta description and focus keyphrase.
* **Fills in bulk.** Work through existing content in small batches. Stop and resume whenever you want.
* **Fills as you publish.** New posts get their empty fields filled when they go live, not while they are half-written drafts.
* **Lets you edit quickly.** Search and edit titles, descriptions and keyphrases in one table, with a search result preview and character counts.
* **Can be undone.** The last 500 changes are logged, each with a revert button.

= Choose who writes the text =

* **Classic.** Shortens your own title and content at a sensible point. Runs on your server and sends nothing anywhere. This is the default.
* **Pollinations.ai.** Free AI, no key needed.
* **WordPress AI Client.** Uses the AI provider already set up for your site, on WordPress versions that include it.
* **Your own provider.** OpenAI, DeepSeek, OpenRouter or any OpenAI-compatible service, with your key.

If the AI does not answer, the Classic text is used and the item is listed so you can retry it.

Good metadata helps people understand your page in search results. It does not guarantee rankings, and search engines may show different text.

Requires Yoast SEO. This plugin is not affiliated with or endorsed by Yoast.

== Third-Party Services ==

Classic mode sends nothing outside your site. If you choose an AI option, the plugin sends the post title and up to 1,500 characters of its content to the service you chose. This happens when you publish or update content with empty fields, run a bulk fill, retry items, or press Generate. Testing your own provider sends a short test message.

= Pollinations.ai =

* Terms: https://pollinations.ai/terms
* Privacy policy: https://pollinations.ai/privacy

= Your own provider =

Data goes to the address you enter, under that provider's terms. For example:

* OpenAI: https://openai.com/policies/terms-of-use and https://openai.com/policies/privacy-policy
* DeepSeek: https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html and https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html
* OpenRouter: https://openrouter.ai/terms and https://openrouter.ai/privacy

= WordPress AI Client =

Data goes to the AI provider set up for your site, under that provider's terms.

== Installation ==

1. Install and activate Yoast SEO.
2. In WordPress, go to Plugins > Add New Plugin and search for "Apiro Auto SEO Metadata Filler".
3. Install and activate it.
4. Open Tools > Auto SEO Metadata, check the settings, then choose Fill missing fields.

== Frequently Asked Questions ==

= Will it overwrite titles and descriptions I wrote? =

No. Only empty fields are filled. "Retry these items" replaces only the plugin's own Classic text.

There is one button that removes everything, "Delete all values". It is kept separate and asks twice.

= Does it work without Yoast SEO? =

It can store the text, but nothing appears in search results until Yoast SEO is active.

= Does it work with WooCommerce products? =

Yes. Turn on Products in the settings.

= Is my API key safe? =

It is encrypted in your database where OpenSSL is available, and is not sent back to the browser after you save it.

= Can I undo a bulk fill? =

You can revert the last 500 changes one by one in the Change Log. For a very large site, make a backup first.

== Screenshots ==

1. Overview: see which SEO fields are missing across your site.
2. Browse and edit every title, description and keyphrase in one table.
3. Edit with a search result preview and character counts.
4. Fill missing fields in bulk, with progress and results.
5. Choose Classic text, free AI, or your own provider.

== Changelog ==

= 1.1.0 =
* New: overview that shows how many published items are missing each SEO field.
* New: redesigned admin screens, a search result preview in the editor, and a new logo.
* Security: post titles and SEO values are now fully escaped on the plugin's admin page. Please update, especially if your site has more than one author.
* Security: the API key is now encrypted in the database and no longer sent to the browser.
* Fixed: retrying failed items no longer overwrites text you wrote yourself.
* Changed: fields are filled when a post is published rather than on its first draft save, so they match the finished post. Bulk fill leaves drafts alone too.
* Changed: "Delete all values" is now separate from the bulk fill buttons.

= 1.0.0 =
* Initial release of Apiro Yoast Auto Filler.
* Features AI engines: Classic (local), Pollinations AI (free), and Custom AI API (OpenAI-compatible).
* Includes bulk processor, failed generation tracking, change logs, and browse & edit inline editor.

== Upgrade Notice ==

= 1.1.0 =
Security update. Please install it, especially if your site has more than one author.
