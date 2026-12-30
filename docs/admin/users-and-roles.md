# Users and roles

![Capell users list](../images/generated/admin/admin-users-list.png)

Manage who can sign in to the admin and what they can do. Capell uses **site-scoped roles**: a person can have one set of permissions on Site A and a different set on Site B.

![Capell roles list](../images/generated/admin/roles-list.png)

## Invite someone

Use **Invite someone** at the top of the Users list to send a link instead of setting a password for the person.

![The invitation form on the Users list](../images/generated/admin/action-invite-user.png)

Leave **Sites they can work on** empty to give the role on every site you have now, or choose the sites to give it on. The sites are fixed when you send the invitation. If you make another site later, open the person from the Users list and choose **Give site access** to add it.

An administrator of certain sites can invite people too. They choose from the sites they look after, and only roles that allow no more than they may do on that site themselves. An address that already has an account elsewhere cannot be invited from there: someone who works on every site adds that person.

The person opens the link from their email and chooses their own password. After seven days the link opens a page saying that the invitation ran out and to ask the person who sent it for a new one. The page does not say who was invited.

The subject and the message name the site they will work on. For someone on two or three sites they name each one; for more, the first two and how many others, such as "Alpha, Beta and 3 more sites". A super admin works on every site, so all of them count. The heading of the email leads to the address of the first site named, and the button to your admin. Someone with no site yet sees the address of your admin instead. The same goes for **Resend invitation** and for the reminder to turn on two-factor sign-in. Each email is in the admin language the person chose, where that language has the text, and otherwise in the language of whoever sends it.

![The page where an invited person chooses a password](../images/generated/admin/action-accept-invitation.png)

## Sign in with a link

A site can let people choose **Email me a sign-in link instead** on the login page. The option is off by default; set `CAPELL_ADMIN_LOGIN_LINK_EMAIL_REQUESTS=true` (config `capell-admin.login_links.email_requests`) to turn it on. While it is off, the login page shows no link option and the request page is not found. Capell emails a link that signs them in once, without their password. The page gives the same answer whether or not the address has an account, so nobody can use it to find out who has one.

![The page for asking for a sign-in link](../images/generated/admin/action-request-sign-in-link.png)

Each link:

- works once, and only after the person presses **Sign in**, so mail scanners that open links cannot use it up
- expires after 15 minutes (`CAPELL_ADMIN_LOGIN_LINK_EXPIRES_IN_MINUTES`)
- stops working when a newer link is sent or the person's password changes
- signs in only people the panel admits. Anyone with two-factor authentication turned on must sign in with their password and code instead.

![The page a used or expired sign-in link opens](../images/generated/admin/action-used-sign-in-link.png)

Operators and automated test harnesses can print a link from the command line with `php artisan capell:user editor@example.com` (see [The first person, and getting back in](#the-first-person-and-getting-back-in)). The command works whether or not the login-page option is on. Set `CAPELL_ADMIN_LOGIN_LINKS_ENABLED=false` to turn links off entirely, including the command.

Requests from the login page are rate limited. Each address receives at most `capell-admin.login_links.max_emails_per_address` links (default 3), and each IP address may make `capell-admin.login_links.max_requests_per_ip` requests (default 10), in every `capell-admin.login_links.request_window_minutes` minutes (default 15). Requests over the per-address limit are dropped without a different answer, so the limit does not reveal who has an account.

## Add a user

People join by invitation, so nobody sets or shares a password for someone else.

1. Open **Users** in the admin sidebar.
2. Click **Invite someone**.
3. Fill **Name** and **Email address**.
4. Choose what they can do. Each role is one line; **See what they can do** opens the full list.
5. Choose the sites they can work on. If you work on every site, you can leave the field empty for all the sites you have now. Sites you make later are not included.
6. Click **Send invitation**. They get an email with a link to choose their own password.

### The first person, and getting back in

`capell:user` is a developer tool for the command line. For an existing person it prints a one-time sign-in link, for example after a lost password:

```bash
php artisan capell:user you@example.com
```

An address nobody uses is refused, so a typo cannot create an account. To add the first person, pass `--create`: the command creates an administrator with full access, then prints their link. In production it asks you to confirm first; add `--no-interaction` as well to skip that question in a script.

```bash
php artisan capell:user you@example.com --create --name="Your Name"
```

If the new account cannot be given admin access, it is not kept.

The link signs a person in for one session. Add `--remember` to keep them signed in on the browser that opens it, as the link at the end of an install on a local site does. On a local site the login page shows this command.

If you [added Capell to a panel your application already had](embedded-panel.md), people keep signing in there as before. The command then creates nothing and says so: add people and reset passwords in your application.

Treat the printed link like a password. It needs sign-in links to be on (`CAPELL_ADMIN_LOGIN_LINKS_ENABLED`), and it refuses someone with two-factor authentication turned on.

## Account actions

Every row on the Users list has a **More actions** menu, and the same menu sits at the top of a person's own page, so you can do everything from either place. Sign-in link items that do not apply, for example to someone with two-factor on, are greyed out with the reason in a tooltip. Items you are not allowed to use are hidden, and on a row where none apply, such as your own, the menu is not shown.

- **Act as owner**: sign in as them to see what they see.
- **Email a sign-in link**: emails them a one-time link that signs them in without a password. It stops working when it is used, when a newer one is sent or when their password changes.
- **Copy a sign-in link**: shows the link so you can hand it over yourself. Anyone holding it can sign in as that person once, so it needs the impersonation permission, is recorded in the activity log and is never offered for a super admin.
- **Force a password reset**: their current password stops working at once and they are emailed a link to choose a new one.
- **Send confirmation link** (not in Capell 1.0.100): emails the person a link that confirms the address they have now. It is there only while the address waits for confirmation, for example after it changed. The link works once, for 60 minutes, and signs nobody in. A newer link replaces it. You can send three links in 15 minutes, and one address can receive three; after that the screen says when you can try again.
- **Resend invitation** and **Edit role permissions**, where they apply.

Apart from **Send confirmation link**, you cannot use these on your own account, and you need to be able to edit the person and sit at or above them: someone who can only edit users cannot reach a super admin this way. Someone who has signed in before is emailed whenever their password changes, whether they, an administrator or a reset link changed it, so a change they did not expect is noticed. Choosing a first password after an invitation sends no email.

## Who can act as whom

**Act as owner** needs the **Impersonate Users** permission (`impersonate_users`). You cannot act as a super admin, an extension author, someone who has that permission too, or someone who may do more than you or works on a site you do not.

If your application has a rule of its own, Capell asks it as well, and both must allow it. Write it as `canImpersonate()` and `canBeImpersonated()` on the User model, a parent class or a trait:

```php
public function canBeImpersonated(?User $actor = null): bool
{
    return $this->department === $actor?->department;
}
```

`canBeImpersonated()` is given the person who is signed in, and `canImpersonate()` the person they want to act as, when the method accepts one. If a method needs anything else, nobody can be impersonated until it is changed. Copying a sign-in link follows the same two rules.

On a standalone install this holds for every impersonation button in the application that signs in a user, including one in another panel. What counts is who the button's guard signs in. A button for people of another model, such as customers, follows only your own rule when it names their guard: `Impersonate::make()->guard('customer')`. Without a guard it signs in a user, so both rules are asked about that user.

Three things to know when you write your own:

- Calling `Impersonation::enter()` directly for models with the trait, or replacing the package's `ImpersonateManager` with your own, skips the check. Ask `canImpersonate()` and `canBeImpersonated($actor)` first.
- Only one of the two methods may ask the other about the other person. Two rules that ask each other never finish.
- A rule that favours some people who ask is given the person who is signed in, so it answers for them.

The installer adds the `HasImpersonation` trait to a User model that has neither method. With the trait, the two methods are Capell's rule, so replacing one in the class replaces Capell's answer. To add a condition and keep Capell's, give the trait's method another name and call it from yours.

## Who can change whom

You can change, delete or copy someone's account when you work on every site they work on, and their roles allow nothing that yours do not. An Administrator can change another Administrator, an Editor or an Author. If someone has a role that allows more than yours, **Edit** is greyed out on the Users list and its tooltip names the role. Ask a super admin to make the change.

The same goes for roles. On a site you can give or remove only roles that allow no more than your own, and a stronger role someone already has is shown but stays as it is. On the **Roles** screen you can change, reset or delete only a role that allows no more than yours, and add to it only permissions you hold yourself. If a role allows more, saving it changes nothing and the message says to ask a super admin. A role can hold a permission the screen does not show, such as one from a package. It counts too, and it stays on the role whenever the role is saved.

You cannot give your own account a role, on any screen: ask somebody who looks after every site. A super admin can.

You can change your own account if your role opens the **Users** screen. An Author or Editor cannot open it, so someone who can changes their account for them. A super admin can change anyone.

## Change a user's password

1. Open **Users** and edit the user.
2. Enter a new **Password** and **Password confirmation**.
3. Save. (Passwords are stored hashed; you cannot read an existing password back.)

## Choose notifications

_Not in Capell 1.0.100: it comes with the release after it._

Everybody opens **Notifications** from the menu under their name and chooses what they hear about, and where: in Capell, by email or in Slack. The list shows only what they may receive. A message marked **Always sent**, such as one about the security of their account, cannot be switched off.

A super admin sets what each role gets under **Settings > Notifications**. This counts until a person makes their own choice. Set **May people change it?** to **No** to fix it for everybody with the role. Somebody with several roles gets everything any of them sends.

The same screen connects Slack. There is one connection for the whole installation, and everybody in the Slack channel can read the messages. A developer adds Laravel's Slack package first; the screen shows the command.

If you may change somebody's account, their page also lets you switch a kind of message on or off for them. They choose the channels themselves.

## Manage roles

- Open **Roles** to create roles and choose the permissions each role grants.
- Give a role on a site from the person's own page or the site's edit page (see below).

## Give someone access to one specific site

Roles are scoped per site. To make someone an editor on just one site:

1. Open **Sites** and edit the target site.
2. Click **Manage site permissions**.
3. Add the user and assign their role for this site.

You can also open a user and choose **Give site access** to add roles on any site you manage, or add a site while creating the user.

The same person can hold a different role on each site, or none.

Two permissions count only for somebody who has them on every site, or for a super admin: managing extensions and running upgrades. Both change the whole installation. The role screen says so beside them.

## Change what someone can do, or take them off a site

Open the person from the **Users** list. **What they can do** says it in words, such as "Editor on all 3 sites", and lists each site with their role there. You only see sites you work on yourself.

A super admin also has these buttons:

- **Change role on all sites** gives them one role on every site they work on, in one step. The sites stay the same.
- **Change role** beside a site changes that site only.
- **Remove from all sites** and **Remove access** take them off. They no longer open those sites, and still sign in if they could before, which the box says before you confirm. Nothing they wrote is deleted.

The two "all sites" buttons also clear roles left on sites that are in the bin or deleted, so a site you bring back stays closed to them until you give access again. When roles are shared by every site, they clear the person's account-wide roles too, except **Super admin**.

Roles of your own application that allow nothing in Capell stay, and the box names them. A role that a page type is kept for counts as one of Capell's, so it goes, also when it is held for the whole account. Where each site keeps its own roles, a role held on a site goes with the site, and the box says so.

Each button says what will change, including each account-wide role it clears, and asks you to confirm. Either every site changes or none does. If someone else changes the person's access while the box is open, nothing is saved and you are asked to look again. You cannot use these buttons on your own account.

Roles are shared by every site unless your developer has turned on roles per site. While they are shared, a person's roles count on all their sites: an Editor on one site and an Author on another can do an Editor's work on both. The page and the **Change role** box warn you when it matters. To let someone do less, use **Change role on all sites**.

### Someone who cannot open any site

A role says what a person can do, not which sites they can open. Only a super admin can open every site. Anyone else with a role but no site signs in and sees no pages. This includes people invited to all sites before invitations gave the role on each site.

The Users list says **Cannot open any site yet** under their status, and so does the top of their own page. Choose **Give site access** there, then pick each site and what they can do on it. They can sign in from then on, also when they already had that role on the site. The page says what changed: a role added, only the sign-in, or nothing.

**Site Health** says how many people have a role but cannot open their site or sign in, and how many people look after every site. Somebody who looks after every site sees it there. **Fix it** opens the Users list with only the people it counted. The same filter, **Has a role but cannot work yet**, is on the list itself.

When an upgrade gives people their site, the activity log has one entry for each of them, with the name of the site.

### Account-wide roles

A role can also belong to the whole account instead of a site. Only **Super admin** needs this. Any other account-wide role opens no site by itself, but adds to what the person may do on every site they work on. With roles per site turned on, it stops applying on a site where that person has a site role. Capell warns you when a grant would leave a role without a site behind.

A super admin finds these under **Account-wide roles** on the person's page, folded away when there are none. Changing them never adds or removes a site. You cannot change your own, and the last super admin keeps the role until someone else has it.

## Restrict a page type to certain roles

On a page type's configurator tab you can choose which roles may see and edit pages of that type. Users without one of the listed roles cannot access those pages.

## Offboard someone

- Choose **Remove from all sites** on their page to keep the account but close every site to them, and clear any **Account-wide roles**, or
- Delete the user from the **Users** list to remove the account entirely.

## Approval workflows and the RBAC model

- An Author can send a page for review; it then waits on the dashboard of people who can publish it.
- A page that is on the site, or due to go live, opens for an Author to read. It names people who can change it. To let Authors change live pages, open **Roles**, edit Author and tick **Publish** for pages.
- Pictures on live pages follow the same review. An Author can upload pictures and change those that only drafts use. A picture on a live page, or used by the site itself, opens for reading and names people who can change it.
- When an editor publishes a page while its Author is still typing, the Author finds the words that are not on the page at the top of it, with a button to copy each. They stay there until the Author deletes them.
- Only an Administrator can add, change or import redirects, because a redirect sends visitors on at once.
- Longer approval workflows (submit → review → approve, with staged copies of live pages) are provided by the optional `capell-app/publishing-studio` package.
- For the underlying RBAC model (Spatie teams, policies, page-type restrictions) see the developer guide: [permissions and approval](../../packages/admin/docs/permissions-and-approval.md).
