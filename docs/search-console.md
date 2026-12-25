# Search Console

Connected to Google Search Console, Quick SEO shows which searches lead to which pages, which pages lose visitors, and which
ones Google doesn't have. You see it on **SEO → Search Console**, on the overview, in a widget, and on each page's SEO field.

The connection goes straight from your site to Google, through an app of your own in Google Cloud. Nobody else gets your
figures, WeDevStudios included.

## Set up the app

Do this once. One project does for all your sites, and it's free. **SEO → Settings → Search Console** has the links and the
address to copy.

1. **Make a project** in Google Cloud.
2. **Switch on the Search Console API** for it.
3. **Say who the app is for.** With Google Workspace, choose “Internal”. Otherwise choose “External”, and then **publish** the
   app: while it's set to “Testing”, Google ends the connection every week.
4. **Create an OAuth client** of the type “Web application”, and add the address that the settings show as an authorized
   redirect URI. Each environment that connects needs its own address there.
5. **Put its ID and secret in your environment**, such as in `.env`:

   ```
   QUICK_SEO_GOOGLE_CLIENT_ID="…"
   QUICK_SEO_GOOGLE_CLIENT_SECRET="…"
   ```

Load the settings again and choose **Connect with Google**. Google may say that it hasn't verified the app. That's your own app,
so you can go on. Sign in with an account that can see the site in Search Console.

Quick SEO then finds the property of each site by itself. You can choose another one.

## What happens then

- **Figures** are fetched once a day, the first time for the last 16 months. Google takes two or three days to finish a day's
  figures. They're stored on your site for 16 months.
- **Google's index:** on the live site, Google is asked about each page every one to three weeks, up to 1,800 a day. This shows
  which pages it doesn't have and why.
- **The sitemap** can be submitted from the control panel if you allowed it when you connected. Otherwise Quick SEO can only
  read.

Google leaves out searches that only a few people made, so the searches add up to less than all clicks.

## If the connection ends

The screens say so, with the reason. The usual ones are that the app is still set to “Testing”, that somebody took back the
access in their Google account, or that the site's security key changed. Connect again; the figures are still there.

**Disconnect** gives the access back to Google. The figures stay unless you delete them too.
