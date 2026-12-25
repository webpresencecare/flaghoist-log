# Receiving posts from Flaghoist Outbound on another site

Flaghoist Outbound can run on a separate site (for example a private one where you write and schedule). After each send it can put the finished post on this timeline too, with its pictures, link card and "Also posted to" links. For that it needs an **application password** of a user of this site with the **Author** role. Use a dedicated user, not an administrator: an application password works everywhere that user may go, so an Author's can add log posts and pictures, nothing more.

## 1. Check the accounts

The timeline files a received post under **your account with the same network key and handle** as on the sending site.

1. Go to **Flaghoist, Log settings, Accounts**.
2. On the **Networks** tab, check that each network has the same **Key** as on the sending site (for example `fedi`, `bluesky`).
3. On the **Accounts** tab, check that each account has the same **Handle** (the @ and upper or lower case do not matter).

Accounts missing here are reported by the sending site's **Test** button, by name.

## 2. Create the user and its application password

1. As an administrator of this site, go to **Users, Add New User** and create a user for the sending site (for example `outbound-sender`), with the role **Author**.
2. Go to **Users, All users**, then that user.
3. Scroll to **Application passwords**.
4. In **New application password name**, type something that says where it is used, for example `Flaghoist Outbound on my writing site`.
5. Select **Add application password**.
6. Copy the password shown (it is shown only once). Keep the spaces or leave them out: both work.

The site must use https: application passwords are only offered on secure sites, and Outbound only sends them over https.

## 3. Give it to the sending site

On the sending site, go to **Flaghoist, Outbound settings, Other timelines**, select **Add timeline**, and fill in:

- **Address**: this site's address, for example `https://example.com` or `https://example.com/social` for a site in a subfolder of a network.
- **User name**: the user from step 2.
- **Application password**: the password you copied.
- **Projects**: whose posts come here.

Then select **Test**: it says whether the password works and which of its accounts have a match here.

## Stopping it

To stop receiving, revoke the application password: **Users, Profile, Application passwords, Revoke**. The posts already received stay on the timeline; delete them like any other entry (their origin is "Sent with Flaghoist Outbound" in **All log posts**). Deleting one for good also deletes the pictures uploaded for it, unless something else uses them.
