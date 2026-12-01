=== Nibtrace – Human-Written Proof of Authorship ===
Contributors: muzip
Tags: authorship, human-written, badge, writing, ai
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Records how posts are written in the block editor, so authors can show how much was written by a human. Opt-in per author; data stays on your site.

== Description ==

Nibtrace records how a post is written in the block editor and shows the measured facts: how much of the saved text was typed in the editor, how much was pasted, how much is not in the record, how long the writing took, and whether the record is intact.

It shows evidence, not a verdict. Someone who retypes text by hand still produces typed text, so every result comes with the measurements it is based on.

= How it works =

* Each author decides for themselves. In the editor's Writing record sidebar, an author reads what is kept and turns recording on; until then nothing is recorded.
* While the author writes, the plugin keeps the text they add and remove, and when, in short intervals, and whether text was typed, pasted or dropped in. It does not record the timing of individual key presses.
* The Writing record sidebar shows the facts of the saved text: the shares typed in the editor, pasted and not recorded, the time spent writing, the writing sessions, the people in the record and the result of the integrity checks.
* The changes of each session are chained with hashes, and a background check every hour finds records that were changed afterwards.
* An author can add a short note to the evidence, such as "Drafted on paper first", with a link to evidence kept elsewhere, and delete their own record of a post at any time.
* An author can share the evidence of a post with a secret link that works without a login, until it is revoked or for 7, 30 or 90 days. The evidence page shows the facts, the version of the post they describe and the author note. A reader can paste the text they received and see how much of it is in the post; this check runs in the reader's browser and sends the text nowhere.
* If the author includes it, the evidence page replays the author's own writing sessions at a chosen speed, and offers the text at the end of the record as a static view with its origins marked, for screen readers.
* If the site owner turns it on, readers see a small writing record badge before or after recorded posts, or where its block is placed. It opens to the facts the site chose to show: the shares typed in the editor and pasted, the time spent writing, the sessions, a note when several people wrote the post or part of the record was deleted, and the tier once tiers are judged. It shows only on posts whose writers accepted the recording notice that says so (by default everyone who wrote in the post; the site owner can ask the post's author only), an author can hide it on any post, in the editor's Writing record or from the posts list, and it never shows when the record failed its integrity check. It contains no link and loads no script.
* The posts list gets a Writing record column.

= Tiers =

Posts are judged in three tiers, Recorded, Mostly human-written and Human-written, by published and versioned criteria. The thresholds are still being measured on real writing samples, so in this version every post says "Not judged yet" and shows its facts.

= Requirements =

* WordPress 7.0 or later with the block editor, and PHP 8.1 or later.
* Posts and pages are recorded by default. Other content types that use the block editor can be chosen in Settings > Nibtrace.

== Frequently Asked Questions ==

= Does it detect AI-written text? =

No. It records how text arrived in the editor: typed, pasted, or added another way. Text written elsewhere and pasted in counts as pasted, whoever wrote it.

= Is anything sent outside my site? =

No. The plugin makes no external requests and needs no account. The records live in your site's database.

= Who can see a record? =

People who can edit a post see the facts of its record. Someone who holds an evidence link sees the evidence page of that link, with the replay if the author included it. Readers see the summary that the reader badge shows, when the site shows it. To answer a personal data request, an administrator can export the full change log with WP-CLI.

= Can I change the badge? =

Yes. In Settings > Nibtrace you choose whether readers see it, where it goes, on which content types, what it shows and what its label says. The Writing record badge block shows it when the placement is "Only where the Writing record badge block is placed"; placed in both a post and a template, the block in the post shows it. It follows your theme's colours and fonts; the block takes colours, spacing and font size from the editor, and the CSS custom properties `--nibtrace-badge-radius`, `--nibtrace-badge-border` and `--nibtrace-badge-gap` change the rest. Developers can hide it on more posts with the `nibtrace_badge_visible` filter and change what it lists with `nibtrace_badge_view`; neither can show it where the plugin hides it. A page cache keeps a badge as it was until the cached page is renewed.

= What happens to the records when I delete the plugin? =

They are kept, unless "Delete all writing records when the plugin is deleted" was chosen in Settings > Nibtrace. While the plugin is not installed, WordPress cannot include them in personal data exports and erasures. Deleting a site from a network always deletes its records.

= Does recording slow down typing? =

No measurable delay was found in testing, also in long posts: the recorder looks at the text at most every 300 milliseconds instead of on every key press, and sends its changes in batches.

= What if an author writes somewhere else first? =

Text pasted from elsewhere counts as pasted. The author note can say where and how the post was written.

= Where is the source code? =

The full source, including the TypeScript of the editor script and how to build it, is on GitHub: https://github.com/ai-vampire/nibtrace-human-written

== Privacy ==

Nibtrace stores personal data only for authors who turn recording on for themselves, after a notice that says what is kept.

* What is stored: for each writing session, the post, the author, when it started and ended, the active writing time, the version of the notice the author accepted, and the changes: the text added and removed, with times, in short intervals, including text deleted later, and whether text was typed, pasted or dropped in. For each author and site: whether recording is on and when the notice was accepted.
* Where: in this site's database. Until the site confirms that it received them, the latest changes wait in the author's browser storage on that device.
* Who sees it: people who can edit a post see the facts of its record (the shares, the time, the number of sessions and people, and the author note), and so does anyone who holds an evidence link of the post (see below). Readers see the summary of the reader badge when the site shows it (see below). The plugin sends nothing to other services.
* How long: until the author deletes their record of a post, the post is deleted, the author's account is deleted, or the record is erased through a personal data request. When part of a record is deleted, the post keeps a note of when that happened and how many sessions were removed, not whose they were.
* Reader badge: off by default. When the site owner turns it on, readers of a recorded post see a summary of its record: by default the shares of typed, pasted, unattributed and unrecorded text, the time spent writing, the number of sessions, a note when several people wrote the post and when part of the record was deleted, and the tier once tiers are judged; the site owner can switch each of these off. It shows only on posts whose writers accepted version 2 of the recording notice, which says so (by default everyone who wrote in the post, or only the post's author if the site owner chooses so), and not on posts where it was hidden. Whether the badge is hidden on a post is kept with the post.
* Evidence links: for each link, the site keeps the post, who created it, when it was created, expires, was revoked and was last opened, and whether it includes the replay; the secret part of the link is kept only as a hash. Anyone who holds a link can open its evidence page: the post's title and state, the name of the person who shared it, the facts of the post's record, the author note and its link, and, if included, the replay of that person's own writing sessions, which shows text deleted later and, while the post is not public (a draft, a private post or one protected by a password, for example), text the public cannot see. The evidence page loads nothing from other sites. A link is deleted with its creator's record of the post, with the post or the creator's account, and by an erasure.
* Visitors of an evidence page: to limit how often one address can ask for the page and its replay, the site counts their requests under a keyed hash of their IP address. The count expires after ten minutes and WordPress then removes it in its regular cleanup of expired data. The address itself is not stored.
* Personal data requests: the plugin adds an exporter and an eraser to WordPress's privacy tools. The export lists the author's recording preferences, a summary of each writing session and the author's evidence links. The full change log is too large for WordPress's export file, so an administrator exports it with WP-CLI: `wp nibtrace export <user>`. The eraser deletes the author's sessions, their evidence links and preferences.
* The plugin suggests a section for your privacy policy in Settings > Privacy > Policy Guide.
* If you ask employees or contractors to record their writing, check your local rules on employee monitoring first. The plugin does not give legal advice.

== Changelog ==

= 0.5.0 =
* First public version.
* Recording in the block editor, turned on by each author after a notice.
* The Writing record sidebar: the facts of the saved text, the tier ("Not judged yet" until the criteria are published), integrity checks, the author note, and deleting one's own record.
* Evidence links: a secret link to a post's evidence page, with the replay of the author's writing and a check of pasted text.
* The reader badge and the Writing record badge block, off until the site owner turns them on.
* A Writing record column in the posts list.
* A settings screen with a welcome card.
* A personal data exporter and eraser, records deleted with an author's account, a suggested privacy policy section, and the WP-CLI commands `wp nibtrace export`, `verify` and `rebuild`.
