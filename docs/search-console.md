# Search Console

Connected to Google Search Console, Quick SEO shows which searches lead to which pages, which pages lose visitors, and which
ones Google doesn't have. You see it on **SEO → Search Console**, on the overview, in a widget, and on each page's SEO field.
The same connection lets audits measure pages with [PageSpeed](audit.md#pagespeed).

## Connect

1. Go to **SEO → Settings → Search Console** and choose **Connect with Google**.
2. A page of WeDevStudios shows the address of your site. Check it and go on to Google.
3. Choose a Google account that sees your sites in Search Console, and tick the box for Search Console.

You come back to the settings, and Quick SEO finds the property of each site by itself. You can choose another one.

If the settings say that the account isn't verified for a site, Google lists it there but gives no figures. Prove in Search Console that
the site is yours, or have one of its owners there add your account as a user. Then open the settings again.

Quick SEO can only read. But it can read all sites of the Google account you choose, so take one that sees no more than needed.
Google lets a Search Console user with restricted access see most data.

The control panel needs an address with https, and the server has to reach `connect.wedevstudios.com` and `googleapis.com`.

## What happens then

- **Figures** are fetched once a day, the first time for the last 16 months. Google takes two or three days to finish a day's
  figures. They're stored on your site for 16 months.
- **Google's index:** on the live site, Google is asked about each page every one to three weeks, up to 1,800 a day. This shows
  which pages it doesn't have and why.
- **The sitemap:** once you've submitted it in Search Console, you see when Google last read it.

Google leaves out searches that only a few people made, so the searches add up to less than all clicks.

Google counts links to a section of a page, such as `/guide#prices`, as pages of their own. Quick SEO adds them to the page, so a page
can be shown there a few more times than in Google's own table.

The figures come straight from Google to your site. A small service of WeDevStudios only opens the door: Quick SEO's app at Google
needs a secret that can't be in a plugin. [What the service gets](privacy.md#the-connection-service) is little, and it keeps
neither your figures nor your access.

## Copies of a site

A copy of the database, such as on a staging site, takes the connection along and says so in the settings. **Disconnect** there only
makes the copy forget it, and the live site stays connected. Quick SEO recognises a copy by its address.

A copy can also have a connection of its own: disconnect it there first, then connect.

## Disconnect

**Disconnect** ends the connection of this site. Other sites with the same Google account go on. The figures stay unless you delete
them too.

**Also end the access of all other sites that use this Google account** is for when somebody could have got hold of the access,
such as after a break-in. You can do the same in your [Google account](https://myaccount.google.com/connections): remove Quick SEO
there.

When the connection service can't be reached at that moment, Quick SEO says so and tries again each hour, for up to two weeks. It
keeps the access for that, encrypted as before, and does nothing else with it. This ends only this site's connection, not those of
the other sites.

## If the connection ends

The screens say so, with the reason. Connect again; the figures are still there. It ends when

- somebody takes back the access in the Google account,
- more than 100 sites use the same Google account: Google then ends the oldest connection. Use another account for some of them,
- nothing was fetched for six months,
- the site's security key changed.

When the connected account doesn't have a site's property, the old figures stay, and the settings say that no new ones come in.
