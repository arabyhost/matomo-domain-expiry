# Domain and SSL expiry for Matomo

## Description

A website whose domain or SSL certificate has expired is offline, or behind a browser warning, for every visitor. Matomo already knows the addresses of all your websites, so this plugin watches the dates for you:

- **An email before it happens.** 30, 14, 7, 3 and 1 days before a domain expires, and 7, 3 and 1 days before a certificate does. You choose the days and who receives the email.
- **One list of all websites** under Administration › Websites › Domain and SSL expiry, the most urgent first, with a button that reads the dates now.
- **A widget** for the dashboard with the dates of the website you are looking at.
- **An API method**, `DomainExpiry.getExpiry`, for your own tools.

There is nothing to register for and no key to enter.

### Where the dates come from

The domain's date comes from its own registry over RDAP, the public protocol that replaced WHOIS. The list of registries is the one that IANA publishes. The certificate's date is read from the website itself.

Some registries do not publish the date. `.de`, `.eu` and a number of other country endings are among them. The list says so for those domains, and their certificate is still watched.

### What leaves your server

- The domain's name, to the registry of its own ending, and a request for the list of registries to `data.iana.org`.
- A normal TLS connection to each of your websites.

Nothing is sent to the authors of this plugin or to anyone else, and no data about your visitors is used. With `enable_internet_features = 0` in Matomo's configuration, nothing is asked at all.

### Requirements

Matomo 5 or 6 with [scheduled tasks](https://matomo.org/faq/on-premise/how-to-set-up-auto-archiving-of-your-reports/) running, and a server that may open connections to port 443. Each version is tested on real installations of Matomo 5.0, 5.8, 5.14 and 6.0.

### About

Made by [ArabyHost](https://arabyhost.com/en/), a domain and hosting company in Cairo. The guide [how to know when a domain or certificate expires](https://arabyhost.com/en/guides/domain-expiry-monitoring/) explains the other ways to watch the dates, with and without Matomo.

This plugin is not made or endorsed by the Matomo project. Matomo is a trademark of InnoCraft Ltd.
