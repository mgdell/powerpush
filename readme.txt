=== PowerPush ===
Contributors: powerpush
Tags: podcast, rss, episodes, hls, proof-of-concept
Requires at least: 6.0
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 0.9.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects one or more existing podcast RSS feeds to WordPress and creates episode posts from them, without ever creating a second podcast feed for any of them.

== Description ==

*Formerly called Pod2WP. To upgrade a site that runs Pod2WP: install and activate PowerPush, then delete the old Pod2WP plugin. Activate PowerPush first, because deleting Pod2WP removes its settings. PowerPush takes over the settings, episodes and sync schedule, and switches Pod2WP off. Posts containing the old `[pod2wp_episode]` shortcode keep working.*

PowerPush is a **proof of concept** built for internal brainstorming. It demonstrates a different way of displaying an existing podcast on an already-built WordPress site.

PowerPush reads one or more existing, external podcast RSS feeds — each configured as its own "show" — and creates/updates WordPress posts (or a dedicated custom post type per show) from their items. The `[powerpush_episode]` shortcode then renders a player card — artwork, an HTML5 audio and/or video player, an HLS video player when available, and links to transcripts/chapters — on each imported post.

**Each show's original podcast RSS feed remains its own single authoritative feed.** PowerPush:

* Never generates a PowerPush podcast feed.
* Never adds imported media as WordPress RSS `<enclosure>` tags, unless you turn on the optional PowerPress integration for a show (see "Filling in PowerPress" below).
* Never modifies the site's existing podcast feed settings.
* Never downloads or copies podcast media into the WordPress media library — only remote URLs from the source feed are stored and rendered.
* Does not require PowerPress and does not assume any particular podcast host (e.g. Blubrry). Any standards-compliant podcast RSS feed should work.

This is not a website builder and not a replacement for PowerPress — it is a proof of concept for a different *display* layer on top of a podcast that's already syndicated elsewhere.

= Multiple shows =

The settings page holds a repeatable list of shows — click **+ Add Another Show** to connect a second (or third, etc.) podcast, each with its own feed URL, destination, default status, and import count, all under one shared automatic-sync schedule. When a show's destination is "Custom post type," you name it (e.g. "Second Show Episodes") and PowerPush registers a post type for it automatically; the underlying post type *slug* is generated once from an internal ID and never changes even if you rename the show later, so permalinks and the archive page stay stable. Sync stats and subscribe/funding links are tracked per show, not globally.

Upgrading from an earlier single-feed version of PowerPush migrates your existing settings into a show automatically the first time the plugin loads, preserving the original `pod2wp_episode` post type slug so already-imported posts and their permalinks keep working unchanged.

= Episode landing page =

When a show's destination is a custom post type, its archive page — `yoursite.com/that-shows-slug/` — lists all its imported episodes using your theme's normal archive template, giving visitors a landing page to browse from. WordPress's own feed route for that archive (e.g. `/that-shows-slug/feed/`) is intentionally left routable rather than disabled outright, but is always 301-redirected to that show's configured podcast feed URL (or to the landing page itself if no feed URL is set yet) — WordPress's feed template never actually renders for it. This keeps the "one authoritative feed per show" rule enforced actively, not just by omission.

= What gets imported =

For each feed item: title, publication date, description/show notes, GUID, main enclosure URL + MIME type, episode artwork (falling back to podcast artwork), episode/season numbers, episode type, duration, explicit rating, transcript URLs, chapters URL, and Podcasting 2.0 alternate enclosures (e.g. an HLS `.m3u8` stream or a direct MP4).

= Display options =

The Settings page has a global "Display options" switch for each of the four namespace-driven front-end features below (transcript links, chapters link, funding button, subscribe links row) — all on by default. These are display-only switches: the data itself is still parsed and stored on every sync regardless, so turning a switch back on later doesn't require re-syncing.

= Subscribe links (RawVoice namespace) =

Feeds that include a channel-level `<rawvoice:subscribe>` tag (common on Blubrry-hosted feeds) advertise subscribe links as *attributes* on that one element — e.g. `feed`, `itunes`, `spotify`, `android`, `email`, `deezer`, `iheartradio`, `pcindex`. Since this is podcast-wide info rather than per-episode, PowerPush parses it once per sync and stores it per show (`powerpush_subscribe_links`, keyed by show ID) rather than duplicating it into every post's meta. The `[powerpush_episode]` shortcode then renders a "Subscribe:" row of links on every imported episode, resolved via that post's own show (unless turned off in Display options). Unrecognized platform attributes still render (using a title-cased version of the attribute name) rather than being silently dropped.

= Funding / donate links (Podcasting 2.0) =

Channel-level `<podcast:funding url="...">Label text</podcast:funding>` tags (a feed may include more than one) are parsed the same way and stored per show in `powerpush_funding_links`, refreshed on every sync. Each renders as a "Support the Show"-styled button on every imported episode (unless turned off in Display options), using the tag's own text content as its label.

= Duplicate protection =

The episode GUID is the primary unique identifier and is stored in post meta (`_powerpush_guid`), alongside which show (`_powerpush_show_id`) imported it. If a feed item has no GUID, PowerPush derives a stable fallback ID from the enclosure URL, then the item permalink, then title+pubdate — so re-running "Sync Now" never creates duplicate posts, even across multiple shows. Existing imported posts are updated in place when their title, description, artwork, or media metadata changes, and skipped (untouched) when nothing changed.

= Coexisting with PowerPress / migrating to it =

A common real scenario: a site already has PowerPress-generated posts from its podcast's native WordPress feed, and the podcaster wants to switch to a hosted feed (e.g. Blubrry Publisher) — often specifically for features PowerPress doesn't support, like HLS video. PowerPush detects this and skips episodes that already exist as a native (non-PowerPush) post on the *same* WordPress site, so pointing it at the new hosted feed won't duplicate the back-catalog.

This works because WordPress gives every post a stable GUID in the standard `?p={ID}` "shortlink" form regardless of permalink structure, and hosted feed publishers (Blubrry Publisher included) preserve that original GUID even when republishing an episode under a different `<link>`/enclosure URL — correct RSS behavior, since a GUID is meant to identify the episode, not its current hosting location. PowerPush checks each item's GUID (falling back to its `<link>`) against this site's own domain; if it resolves to an existing, non-PowerPush post here, that episode is skipped rather than imported again. It's a no-op — and safe to leave on — for the common case of importing a feed hosted on a different domain than this site.

PowerPush also compares each item's GUID with the one WordPress stored on every existing post. That covers episodes brought in earlier by PowerPress's own RSS importer (which keeps the source feed's GUIDs), and a site whose domain has changed since its older episodes were posted. Skipped episodes stay ordinary PowerPress posts, without PowerPush's player.

In practice this means: old episodes already posted via PowerPress stay exactly as they are (PowerPush never touches or manages them), while new episodes published only through the hosted feed going forward get imported normally, with the video/HLS features PowerPress couldn't provide.

= Filling in PowerPress (optional) =

Each show has a **PowerPress** setting, off by default: "Add these episodes to this site's PowerPress podcast feed." When it's on and PowerPress is active, every sync also fills in PowerPress's own episode field, so PowerPress's feed (`/feed/podcast/`) carries the imported episodes: media file, duration, artwork, season/episode numbers, episode type, explicit rating, chapters, and one transcript (PowerPress holds one per episode; VTT is preferred, then SRT).

A second switch, on by default, includes the feed's Podcasting 2.0 alternate enclosures, such as HLS video.

* PowerPush still generates no feed itself; PowerPress does. The result is a second public feed for the same show, so keep submitting only one of them to podcast directories.
* Episodes keep their original GUIDs in this site's feeds, so apps don't treat them as new.
* Works for regular posts and custom post types. If PowerPress's default channel is set to one specific post type, that choice is respected.
* Turning it on takes effect at the next sync, for the episodes within "Episodes to import". Turning it off, or removing the show, takes that show's episodes out as soon as you save.
* PowerPress fields you change by hand are never overwritten or removed, and an episode you remove from PowerPress stays removed. Saving a post without changing its PowerPress fields doesn't count as a change. To hand an episode back to PowerPush, clear its PowerPress fields, then turn the show's PowerPress setting off, save, turn it back on, save, and sync.
* Posts with "Stop PowerPush from updating this post" checked are skipped by syncs.
* Podcast-level settings (title, artwork, categories, number of episodes in the feed) are not imported; set those in PowerPress.
* All shows with this on share PowerPress's one default feed.

= Local edit protection =

Every imported post has a "PowerPush" box on its edit screen with a **"Stop PowerPush from updating this post"** checkbox. Once checked, future syncs skip updates to that post (they never delete it either way).

== Installation ==

1. Copy the `powerpush` folder into `wp-content/plugins/` on your WordPress install (or zip it first — see "Packaging for install" below).
2. In WP Admin, go to **Plugins** and activate **PowerPush**.
3. Go to the new **PowerPush** item in the admin menu.
4. In the first show panel, paste a podcast RSS feed URL, choose a destination (regular posts, or a custom post type — give it a name if so) and a default status (Draft or Published), and click **Save Settings**.
5. Click **Preview Feed** to sanity-check the feed without importing anything.
6. Click **Sync Now** to import episodes for that show.
7. Open one of the imported posts on the front end to see the `[powerpush_episode]` player.
8. To connect a second podcast, click **+ Add Another Show**, fill in its own feed URL/destination/etc., and **Save Settings** — its **Sync Now** button appears once saved.

= Packaging for install =

From the folder that *contains* `powerpush/`, run:

`zip -r powerpush.zip powerpush -x "*.DS_Store"`

Then in WP Admin: **Plugins → Add New → Upload Plugin**, choose `powerpush.zip`, install, and activate.

== Testing Instructions ==

1. **Activate** the plugin and confirm no PHP notices/warnings appear and no new feed URL (e.g. `/that-shows-slug/feed/`) resolves on the front end for any configured show.
2. **Preview Feed** with a valid podcast RSS URL — confirm feed title, description, and a handful of sample episodes appear, and confirm no posts were created.
3. **Sync Now** — confirm the report shows the expected found/created/updated/skipped counts, and that posts appear under Posts (or that show's custom post type) matching the destination setting and default status you configured.
4. **Sync Now again** — confirm `created` is 0 and episodes are reported as `skipped` (or `updated` only if the feed itself changed in between), i.e. no duplicate posts.
5. Open an imported post — confirm the shortcode renders artwork, an audio and/or video player, and (when present) transcript/chapters links, and that the raw enclosure URL is not visible in the rendered post text.
6. Edit an imported post's content, check **"Stop PowerPush from updating this post"**, save, then **Sync Now** again — confirm your edit is preserved and the post is reported as `skipped`.
7. Test with an **auto sync** schedule set to Hourly/Twice daily/Daily — confirm a cron event is scheduled (e.g. via a debug plugin or `wp cron event list`), and confirm each show's manual **Sync Now** button still works when auto sync is left **Disabled**.
8. **Multi-show**: click **+ Add Another Show**, fill in a second feed with a different destination/name than the first, Save Settings, then Sync Now on each independently — confirm episodes land in the correct post type per show, each show's stats/subscribe/funding counts stay separate, and removing a show (Remove Show + Save Settings) stops it from appearing without deleting its already-imported posts.

= Sample checklist: audio-only feed =

- [ ] Preview Feed shows episode titles/dates with no errors.
- [ ] Sync Now creates one post per episode.
- [ ] Post content begins with `[powerpush_episode]` followed by the show notes.
- [ ] Front end shows artwork (or podcast artwork fallback) + an HTML5 audio player that plays the enclosure.
- [ ] No video toggle appears (audio-only episodes should not show a Watch/Listen switch).
- [ ] Running Sync Now a second time creates 0 new posts.

= Sample checklist: HLS / alternate-enclosure feed =

- [ ] Preview Feed flags episodes that carry an HLS alternate enclosure.
- [ ] Sync Now imports the `podcast:alternateEnclosure` / `podcast:source` data into `_powerpush_alt_enclosures`.
- [ ] Front end shows a **Watch Video / Listen to Audio** toggle when both an audio enclosure and an HLS (or direct video) alternate are present.
- [ ] hls.js is only requested on pages containing that episode (check your browser's network tab on a non-episode page — it should not load).
- [ ] The HLS video plays back, and falls back to the direct video file (if the feed has one) when the stream can't be played.
- [ ] Transcript and/or chapters links appear when the feed provides them.
- [ ] Running Sync Now a second time creates 0 new posts and reports the unchanged episode as skipped.

== Architecture Overview ==

* `powerpush.php` — plugin bootstrap: constants, file includes, activation/deactivation hooks.
* `includes/class-powerpush-plugin.php` — wires the other classes together on `plugins_loaded`; owns activation/deactivation logic.
* `includes/class-powerpush-upgrade.php` — one-time move of settings, episode data and sync schedule from the plugin's old name, Pod2WP.
* `includes/class-powerpush-cpt.php` — registers one post type per show that uses a "Custom post type" destination, and redirects each show's archive feed route to its own authoritative feed.
* `includes/class-powerpush-feed-parser.php` — fetches a feed via `fetch_feed()`/SimplePie and normalizes each item, understanding the RSS enclosure, iTunes, Podcasting 2.0, `content:encoded`, and RawVoice (`subscribe`) namespaces. Stateless — takes a feed URL, knows nothing about shows.
* `includes/class-powerpush-sync.php` — turns normalized feed items into WordPress posts for one show at a time (`run_sync( $show )`): GUID+show-scoped duplicate lookup, change-hash based updates, meta storage (including which show a post belongs to), sync-lock handling, and per-show subscribe/funding-links and stats options.
* `includes/class-powerpush-powerpress.php` — the optional PowerPress integration: writes/removes PowerPress's episode field, adds custom post types to its feed, and keeps original GUIDs.
* `includes/class-powerpush-renderer.php` — the `[powerpush_episode]` shortcode, conditional front-end asset loading (including hls.js only when needed), and the "Stop PowerPush from updating this post" meta box (registered across every show's post type).
* `includes/class-powerpush-cron.php` — schedules/clears the optional WP-Cron auto-sync event (one shared schedule) using WordPress's built-in `hourly`/`twicedaily`/`daily` schedules; the callback loops every configured show.
* `includes/class-powerpush-admin.php` — the repeatable show-panel settings page, the show data model (`get_shows()`/`get_show()`/legacy-settings migration), its form handler, and the Preview Feed / Sync Now AJAX endpoints (nonce + `manage_options` gated, scoped to one show by ID).
* `assets/js/admin.js`, `assets/css/admin.css` — admin screen behavior/styling: add/remove show panels, the destination-type toggle, and per-panel Preview/Sync handling.
* `assets/js/frontend.js`, `assets/css/frontend.css` — front-end player toggle and hls.js bootstrap/styling.
* `uninstall.php` — removes PowerPush's own options only; never touches imported posts.

Data flow: **Feed_Parser::parse()** (read-only, one feed URL) → **Sync::run_sync( $show )** (writes posts/meta for one show) → **Renderer** (reads meta + that post's show ID at render time to build the shortcode output) → **Admin** (owns the show list and is a thin per-show UI layer over Feed_Parser/Sync). Each class has one job; the admin UI and cron both trigger the same `Sync::run_sync( $show )` entry point, once per configured show.

== Known Proof-of-Concept Limitations ==

* Assumes a reasonably well-formed feed; it does not attempt to repair malformed XML or missing required RSS elements.
* No pagination/incremental fetch — each sync re-parses the whole feed (bounded by "Episodes to import").
* Preview Feed samples up to 5 items for display; it is not a full validation report.
* No handling for a feed that moves its GUIDs around (a GUID change on the source feed will be treated as a new episode).
* The "already on this site" native-post detection relies on the feed keeping each episode's original GUID (or a link to this site). If the feed gives an existing episode a genuinely different GUID, it will be imported as a new post.
* RawVoice subscribe links are recognized under the two namespace URIs seen in practice (`https://blubrry.com/developer/rawvoice-rss/` and the older `http://www.rawvoice.com/rawvoiceRssModule/`); a feed using a different URI for that namespace won't be picked up.
* No admin UI for viewing/bulk-managing per-episode locks — the checkbox is per-post on the edit screen only.
* Chapters are linked to, not rendered/parsed inline.
* No block-editor block, no WP-CLI command, no multisite awareness, no WooCommerce integration — out of scope for this proof of concept by design.
* hls.js 1.5.17 is bundled unmodified in `assets/js/vendor/` (Apache 2.0 license; source: https://github.com/video-dev/hls.js). Its URL is filterable (`powerpush_hls_js_src`).
* Minimal error recovery: a feed fetch failure surfaces a message in the admin report rather than retrying automatically.
* A show's custom post type *slug* is auto-generated and permanent (not directly editable) to guarantee it never collides or breaks existing permalinks; only its display name/labels can be changed after creation.
* Removing a show (Remove Show + Save Settings) stops syncing it and un-registers its post type, but does not delete its already-imported posts — they remain in the database, just without an active post type registration, until the show is re-added (or manually cleaned up).
* All shows share one automatic-sync cadence; per-show schedules aren't supported.

== Frequently Asked Questions ==

= Does this replace my podcast's RSS feed? =

No. PowerPush only reads your existing feed. It never generates, replaces, or redirects a podcast feed. If you also use PowerPress, you can choose to add imported episodes to PowerPress's feed; that is off by default.

= Does it download my audio/video files? =

No. Only the remote URLs from your feed are stored and referenced in the player; media is streamed directly from your existing host.

= What happens if I edit an imported post? =

Your edits stay until the next sync updates that post again — unless you check "Stop PowerPush from updating this post" on that post's edit screen, after which syncs will skip it entirely (but never delete it).

== Changelog ==

= 0.9.2 =
* Security: shortcodes and blocks in a feed's show notes are no longer run by this site.
* Security: embedding a draft, private or password-protected episode by ID no longer reveals it to people who can't view it.
* Security: a show's feed can no longer overwrite another show's episodes by reusing their GUIDs.
* Security: hls.js is now included in the plugin instead of being loaded from an outside server.
* Security: every feed request now refuses private network addresses.
* Fix: a failed Preview Feed or Sync Now shows its error message again.
* Fix: backslashes in titles, show notes and GUIDs are kept.
* Fix: themes no longer override the look of the funding button and the transcript and subscribe links.
* Uninstalling also removes the display options.

= 0.9.1 =
* Fix: HLS video no longer shows a loading spinner before it's started. A play button is shown instead, and the stream isn't contacted until someone presses play.

= 0.9.0 =
* Rename the plugin from Pod2WP to PowerPush, including its folder, shortcode (`[powerpush_episode]`), settings and stored episode data. A one-time upgrade moves existing sites over, and the old shortcode still works. Custom CSS aimed at `.pod2wp-…` classes needs to use `.powerpush-…` instead.
* Add an optional, per-show PowerPress integration (off by default): syncing also fills in PowerPress's episode fields, so its podcast feed carries the imported episodes with their original GUIDs. Alternate enclosures such as HLS video have their own switch.
* Skip episodes that PowerPress's own RSS importer already brought in, and existing posts on a site whose domain has since changed, instead of importing duplicates.
* Fix: the audio player's play and pause icons look the same in every font.
* Play HLS instead of the direct video file when the feed has both, so video adapts to the viewer's connection. The direct file is the automatic fallback. No video is downloaded until someone presses play.
* Fix: HLS-only video no longer fails to start in browsers that claim to support HLS but can't play the stream.
* Fix: two episodes whose GUIDs differ only by upper/lower case are no longer treated as the same episode, which let one overwrite the other.

= 0.8.0 =
* Add global "Display options" switches (Settings page, alongside Automatic Sync) to turn the transcript links, chapters link, funding/donate button, and subscribe links row on or off independently. Applies to every show. These only control what the shortcode displays — Sync still always parses and stores the underlying `podcast:`/`rawvoice:` namespace data for every show, so turning a switch back on later takes effect immediately without a resync. All four default to on, so upgrading doesn't change anything until you actually flip one off.

= 0.7.3 =
* Fix stale `_powerpush_show_id` on posts imported before a show was removed and re-added (which generates a new show ID) — subscribe/funding links resolved to the wrong (now-empty) show and silently stopped rendering on already-imported posts. The stored show ID is now corrected on every sync a post is matched in, not just backfilled when completely empty.

= 0.7.2 =
* Video player now reserves a 16:9 box (via CSS `aspect-ratio`) before playback starts, avoiding a layout jump once metadata loads. Square episode/podcast artwork used as the poster is letterboxed (`object-fit: contain`) within that box against the player's black background, rather than cropped.

= 0.7.1 =
* Fix the Watch Video / Listen to Audio tab buttons rendering with invisible or theme-mangled text on some sites — the inactive tab had no explicit color/weight/line-height of its own, so it could inherit an active theme's generic button styling (seen on a real test site as blank-looking buttons). Both states now declare their own styling explicitly.

= 0.7.0 =
* Skip episodes already represented by a native (non-PowerPush) post on this site — e.g. PowerPress posts — instead of importing a duplicate. Matches via WordPress's standard `?p={ID}` GUID shortlink format (which hosted feed publishers like Blubrry Publisher preserve even after republishing an episode under a different link), so this works whether PowerPush is pointed at the site's own native feed or a separate hosted feed for the same show. A no-op, safe to always leave on, whenever the feed's items don't reference this site at all.
* New "Already on this site (skipped)" stat per show, broken out from the general skipped count.

= 0.6.1 =
* Fix ugly show URLs: permalinks/archive pages for a custom-post-type show were using the internal, auto-generated post type identifier (e.g. `/p2w_75da1461/episode-title/`) as the URL slug too. Separated the two — a new `url_slug`, derived from the show's name (collision-checked against other shows) and just as permanent, is now used for permalinks/the archive URL, while the opaque ID-derived slug stays purely internal. Shows created before this fix pick up a readable URL automatically the next time you click Save Settings.

= 0.6.0 =
* **Multiple shows.** The settings page is now a repeatable list — Add/Remove Show — instead of a single feed configuration. Each show has its own feed URL, destination (regular posts, or a custom post type you name), default status, and import count.
* Custom post types are now registered dynamically per show, with an auto-generated, permanent slug (derived from an internal show ID, not the editable name) so renaming a show never breaks its permalinks or archive page.
* Sync stats, subscribe links, and funding links are now tracked per show instead of in single global options.
* Every imported post now stores which show it belongs to (`_powerpush_show_id`); duplicate detection is scoped to GUID + show, with a fallback to the old GUID-only lookup so posts imported before this update aren't duplicated.
* Automatic sync remains a single shared schedule that syncs every configured show.
* Existing single-feed installs are migrated automatically on first load, preserving the original `pod2wp_episode` post type slug so already-imported posts and permalinks are unaffected.

= 0.5.0 =
* Parse and render Podcasting 2.0 `<podcast:funding>` links as a "Support the Show" button on episode posts, using the tag's own text as the label. Podcast-level, stored once in `powerpush_funding_links` and refreshed each sync (same approach as subscribe links).
* Subscribe and funding links now share a single fetch/parse pass instead of two separate HTTP requests per sync.

= 0.4.0 =
* Add a landing/archive page for the "Podcast Episodes" post type (`/podcast-episodes/`), using the theme's normal archive template.
* Its feed route is routable (not disabled) but always 301-redirects to the configured podcast feed URL — actively enforced, not just omitted — so it can never serve a second podcast feed.

= 0.3.0 =
* Fix imported post dates: the feed's `<pubDate>` was being converted using PHP's server timezone instead of WordPress's configured site timezone, which could shift the stored time (and occasionally the calendar day). Now derived from an unambiguous Unix timestamp and converted via `get_date_from_gmt()`.
* Re-apply the corrected date on every sync (not just at creation) so already-imported posts self-heal on their next sync, instead of staying wrong forever. Locked posts (`_powerpush_sync_locked`) are unaffected, same as any other field.

= 0.2.0 =
* Prefer a direct (CORS-free) video alternate enclosure over HLS for playback; fall back to HLS via hls.js only when no direct alternate exists.
* Parse RawVoice `<rawvoice:subscribe>` channel-level subscribe links and render them on episode posts.
* Fix front-end asset loading on non-singular views (blog index/archive) that render full post content.
* Share a single `<video>` element between the "Watch Video" and "Listen to Audio" tabs, with a custom play/pause + progress bar for audio mode, so switching never interrupts playback or loses position.

= 0.1.0 =
* Initial proof-of-concept release.
