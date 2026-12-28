# Community Tours

A WordPress plugin for groups that travel together. Each tour has a map, a programme day by
day, and an album that the group fills with its own stories and photos.

I wrote it for the study tours of the [IARF](https://iarf.net), where it has been in use since
2026, and made it public so that other groups can run it on their own sites.

<p>
  <img src="docs/tour-desktop.webp" width="72%" alt="A tour on a computer: the map with numbered stops and the lines between them, and below it the days and the card of a stop">
  <img src="docs/tour-phone.webp" width="22%" alt="The same tour on a phone, with the card of a stop on the map">
</p>

This is the example tour that you can add to a new site with one click.

## What it does

- **Map and programme.** Days and stops with times, addresses, photos, documents and the way
  from one stop to the next. The map works without a key.
- **Stories.** Travellers post text, photos and videos at a stop, reply, like and mention each
  other. Photos from a whole day can be sorted by the place where they were taken.
- **On the road.** A tour can be saved on the phone and read without a connection, put into a
  calendar that updates itself, printed, or shown as a slideshow.
- **Announcements.** When the coach leaves earlier, the organisers tell everybody at once, by
  email and, if people want, as an alert on the phone.
- **An editor for organisers.** Drag stops into order, draw routes, search for free photos,
  copy a tour for the next group.
- **Privacy.** You decide per tour who sees it and who writes in it. Photos are kept in a
  folder without a web address and served only to those who may see them. The export and
  erasure tools of WordPress include the tours.
- **AI assistants**, if you allow them, through a built-in MCP server. An assistant can do what
  the person who signed in can do, and no more.

BuddyPress is optional. With it, a tour can belong to a group. The IARF Network and WordPress
MCP Connect plugins are optional as well: with them, alerts and signing in go through the
systems of the site.

## Install

You need WordPress 6.8 or later and PHP 8.2 or later with the GD and EXIF extensions.

1. Download `community-tour-<version>.zip` from the
   [releases](https://github.com/lukaszliniewicz/community-tours/releases).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the file and
   activate it. The file has about 11 MB. If WordPress answers that it is too large, or that
   "the link you followed has expired", the server accepts only smaller uploads: ask your host
   to raise the limit, or unpack the file into `wp-content/plugins`. Updates are not affected.
3. Under **Settings > Permalinks**, choose anything but "Plain".
4. Open **Community Tours** in the menu and follow **Getting started**: one button makes the
   page with the list of tours, one lets people put the tours on their phones, and one adds an
   example to look around in, three days on Lake Lucerne.

WordPress tells you when there is a new version, and installs it like that of any other plugin.

### Settings worth knowing

- **Pages.** Tours open below the page with the list, for example under `/tours/`, and the
  help for travellers under `/tours/help/`. `[community_tour_directory]` puts the list on a
  page, `[community_tour id="3"]` a single tour, and `[community_tour_docs]` the help.
- **Help.** There is a complete guide for travellers and organisers. You can change it, and
  add to it for a single tour.
- **The folder for photos.** Originals are kept outside the public website, in a folder that
  PHP can write to. To choose it, set `COMMUNITY_TOUR_PRIVATE_MEDIA_DIR` in `wp-config.php`.
  The dashboard and Site Health say when it cannot be used.
- **Maps.** OpenStreetMap needs no key. Google Maps, Stadia and finding routes along roads
  need keys from the settings page. Visitors can see browser keys, so restrict them to the
  address of your site.
- **Who can create tours.** Administrators, and the people they choose on the settings page.
- **Rate limits.** Behind a proxy or CDN, return the address of the visitor from the filter
  `community_tour_rate_limit_peer`. Otherwise all visitors share one limit.

## Connect an AI assistant

Turn on "Let people use the tours with an AI assistant" on the settings page, which then shows
the address, `https://example.org/wp-json/community-tour-mcp/v1/mcp`. There you also choose
whether assistants may only read. What an assistant reads, stories included, goes to the
company that runs it, so mention it in your privacy notice.

There are two ways to sign in.

**With an Application Password**, on any site. Create one in WordPress under **Users >
Profile**. WordPress offers them only on sites with HTTPS, or with `WP_ENVIRONMENT_TYPE` set to
`local`. Give the assistant the address and, as Basic authentication, the user name and the
password. For Claude Code:

```sh
claude mcp add --transport http community-tours \
  https://example.org/wp-json/community-tour-mcp/v1/mcp \
  --header "Authorization: Basic $(printf '%s' 'USER:APPLICATION PASSWORD' | base64 | tr -d '\n')"
```

An Application Password opens the whole WordPress REST API as that person, far beyond the
tours. Give an administrator's assistant a separate account that organises the right tours and
has no other rights. In a connector shared by a team, one password makes everybody the same
person, so give each their own.

**Through a sign-in page (OAuth)**, on a site that also has the plugin WordPress MCP Connect.
The assistant then needs only the address, and the person sees what it asks for and agrees or
not. The permissions are `community-tours.read`, `.stories.read`, `.write` and
`.stories.write`, and only when a tool needs them `.sharing.write` and `.admin`.

If the server answers 401 to a correct password, the web server may be dropping the
`Authorization` header; Site Health in WordPress checks this. To keep a log of use, hook
`community_tour_mcp_tool_call`. It says who called which tool for which tour, and never what
was read.

## Translate

The plugin is written in English. Each release contains `languages/community-tour.pot` with all
texts, those of the app included. Make a translation from it with [Poedit](https://poedit.net),
or on your website with Loco Translate. The interface then follows the language of the website.

If you would like others to have your translation, open a pull request that adds it as
`wp/community-tour/languages/community-tour-<locale>.po`, for example `community-tour-de_DE.po`.

## Develop

| Folder | What is in it |
| --- | --- |
| `frontend/` | the app, in React and Vite, with its tests |
| `wp/community-tour/` | the plugin: REST API, services, templates and tests |
| `wp/community-tour/mcp/` | the library for AI assistants, with its own Composer file |

In `wp/community-tour/`, `composer lint` and `composer analyse` check the PHP.

[CONTRIBUTING.md](CONTRIBUTING.md) says how to set it up, test it and send a change. Please
report security problems as described in [SECURITY.md](SECURITY.md).

## Licence

Copyright 2026 Lukasz Liniewicz. Community Tours is free software under the
[GNU General Public License, version 3 or later](LICENSE). The packages it includes keep their
own licences, which are in the plugin's `assets/licences.md` and `vendor` folders.
