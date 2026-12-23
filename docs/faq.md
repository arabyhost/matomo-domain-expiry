## FAQ

__When are the dates read?__

Once a day, by Matomo's scheduled tasks. A date that is more than 60 days away is read again after a week, a nearer one every day. The button "Check now" reads them at once.

__Why does the list say that the registry does not publish the date?__

Each country runs its own ending. The registries of `.de`, `.eu` and some others keep the expiry date private, or do not offer RDAP yet. Look the date up at the company the domain is registered with. The certificate of such a website is still watched.

__I renewed the domain, and the old date is still there.__

Press "Check now". Some registries need a few hours to show the new date.

__Which addresses are checked?__

The main address and the additional addresses of every website in Matomo. IP addresses and names that exist only inside a network, such as `intranet` or `shop.local`, are left out. Several addresses under one domain are asked for once.

__No email arrives.__

Emails use Matomo's own mail settings under Administration › System › General settings. Each step is told once, so a new email comes on the next of your days. An email that the mail server refused is sent again the next night.

__Can I get fewer emails?__

Yes. The days are in the plugin's settings. With 7 as the only day, one email goes out a week before a date, and one more if the date passes.
