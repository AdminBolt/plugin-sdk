# Plugins that track website visitors

Some plugins count the visitors of a customer's website: analytics, heatmaps,
A/B tests, chat widgets that remember a visitor. The visitors are not your
users and not the customer's either. They never saw your plugin, and in the
EU and UK the law decides whether the customer's website may store anything
on their device without asking first (the ePrivacy rules, and the GDPR for
what is stored). The customer is the one who has to get this right, and your
plugin decides how hard that is.

This page says what a plugin like that should do. Review looks for it.

## Work without cookies by default

The code or snippet your plugin gives the customer should store nothing on the
visitor's device unless the customer chooses otherwise. Many privacy regulators
accept first-party analytics without a consent banner when it sets no cookies,
shortens IP addresses and keeps the data to the website owner. A default that
needs a banner makes every customer who does not read the small print break
the law on day one.

Matomo, for example, does this with one line before the first page view:

```js
_paq.push(['disableCookies']);
```

## Offer the other choices, in plain words

Let the customer pick per website, and change the snippet to match:

| Choice | What the snippet does | When it fits |
|---|---|---|
| Without cookies | Stores nothing on the device. | Most websites. The default. |
| Cookies after consent | No cookies until the website's consent banner says the visitor agreed, then cookies. | Websites that already show a consent banner. |
| Cookies on every visit | Cookies as soon as the page loads. | Websites whose consent tool only loads the snippet after the visitor agrees, or that are not subject to these rules. |

Next to the choice, say in one or two sentences what each one means for the
customer and their visitors, including what they lose (without cookies,
returning visitors are counted as new). Changing the choice does not change the
snippet already on the website, so say that the new snippet has to be pasted.

For "after consent", tell the customer exactly what their banner has to run
once the visitor agrees. For Matomo:

```js
_paq.push(['requireCookieConsent']);            // in the snippet, before the first page view
_paq.push(['rememberCookieConsentGiven']);      // what the banner runs on consent
```

## Keep the data where you say it is

- Shorten or drop visitors' IP addresses before they are stored, and say so.
- Send nothing about visitors to a third party, your own service included,
  unless the plugin's description and the customer's page say so plainly.
- If the data does leave the server, say where to, and why.

## Help with the privacy policy

Give the customer a short paragraph they can copy into their privacy policy:
what is counted, by which tool, where it runs, whether cookies are used (and
only after consent, if that was chosen) and that the data is not shared. Make
it follow their choice.

## Say it is not legal advice

You are giving the customer what they need to decide, not deciding for them.
End the guidance with a line saying it is general information and not legal
advice, and that they should ask whoever looks after their privacy policy if
they are not sure.

## An example

The AdminBolt Matomo plugin does all of the above on its Website Analytics
page: [AdminBolt/plugin-matomo](https://github.com/AdminBolt/plugin-matomo).
