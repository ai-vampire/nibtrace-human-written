=== Written by Human ===
Contributors: muzip
Tags: authorship, human-written, writing, ai, transparency
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.4.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Records how posts are written in the block editor, so authors can show how much they typed themselves. Opt-in per author; data stays on your site.

== Description ==

Written by Human records how a post is written in the block editor and shows the measured facts: how much of the saved text was typed in the editor, how much was pasted, how much is not in the record, how long the writing took, and whether the record is intact.

It shows evidence, not a verdict. Someone who retypes text by hand still produces typed text, so every result comes with the measurements it is based on.

= How it works =

* Each author decides for themselves. In the editor's Writing record sidebar, an author reads what is kept and turns recording on; until then nothing is recorded.
* While the author writes, the plugin keeps the text they add and remove, and when, in short intervals, and whether text was typed, pasted or dropped in. It does not record the timing of individual key presses.
* The Writing record sidebar shows the facts of the saved text: the shares typed in the editor, pasted and not recorded, the time spent writing, the writing sessions, the people in the record and the result of the integrity checks.
* The changes of each session are chained with hashes, and a background check every hour finds records that were changed afterwards.
* An author can add a short note to the evidence, such as "Drafted on paper first", and delete their own record of a post at any time.
* The posts list gets a Writing record column.

= Tiers =

Posts are judged in three tiers, Recorded, Mostly human-written and Human-written, by published and versioned criteria. The thresholds are still being measured on real writing samples, so in this version every post says "Not judged yet" and shows its facts.

= Coming later =

A shareable evidence page for clients and readers with an optional replay of the writing, and an optional badge under posts.

= Requirements =

* WordPress 7.0 or later with the block editor, and PHP 8.1 or later.
* Posts and pages are recorded by default. Other content types that use the block editor can be chosen in Settings > Written by Human.

== Frequently Asked Questions ==

= Does it detect AI-written text? =

No. It records how text arrived in the editor: typed, pasted, or added another way. Text written elsewhere and pasted in counts as pasted, whoever wrote it.

= Is anything sent outside my site? =

No. The plugin makes no external requests and needs no account. The records live in your site's database.

= Who can see a record? =

People who can edit a post see the facts of its record. No screen shows the detailed change log in this version; to answer a personal data request, an administrator can export it with WP-CLI.

= What happens to the records when I delete the plugin? =

They are kept, unless "Delete all writing records when the plugin is deleted" was chosen in Settings > Written by Human. While the plugin is not installed, WordPress cannot include them in personal data exports and erasures. Deleting a site from a network always deletes its records.

= Does recording slow down typing? =

No measurable delay was found in testing, also in long posts: the recorder looks at the text at most every 300 milliseconds instead of on every key press, and sends its changes in batches.

= What if an author writes somewhere else first? =

Text pasted from elsewhere counts as pasted. The author note can say where and how the post was written.

= Where is the source code? =

The full source, including the TypeScript of the editor script and how to build it, is on GitHub: https://github.com/ai-vampire/written-by-human

== Privacy ==

Written by Human stores personal data only for authors who turn recording on for themselves, after a notice that says what is kept.

* What is stored: for each writing session, the post, the author, when it started and ended, the active writing time, the version of the notice the author accepted, and the changes: the text added and removed, with times, in short intervals, including text deleted later, and whether text was typed, pasted or dropped in. For each author and site: whether recording is on and when the notice was accepted.
* Where: in this site's database. Until the site confirms that it received them, the latest changes wait in the author's browser storage on that device.
* Who sees it: people who can edit a post see the facts of its record (the shares, the time, the number of sessions and people, and the author note). Nothing is sent outside the site.
* How long: until the author deletes their record of a post, the post is deleted, the author's account is deleted, or the record is erased through a personal data request. When part of a record is deleted, the post keeps a note of when that happened and how many sessions were removed, not whose they were.
* Personal data requests: the plugin adds an exporter and an eraser to WordPress's privacy tools. The export lists the author's recording preferences and a summary of each writing session. The full change log is too large for WordPress's export file, so an administrator exports it with WP-CLI: `wp written-by-human export <user>`. The eraser deletes the author's sessions and preferences.
* The plugin suggests a section for your privacy policy in Settings > Privacy > Policy Guide.
* If you ask employees or contractors to record their writing, check your local rules on employee monitoring first. The plugin does not give legal advice.

== Changelog ==

= 0.4.0 =
* First version for the plugin directory.
* Recording in the block editor, turned on by each author after a notice.
* The Writing record sidebar: the facts of the saved text, the tier ("Not judged yet" until the criteria are published), integrity checks, the author note, and deleting one's own record.
* A Writing record column in the posts list.
* A settings screen with a welcome card.
* A personal data exporter and eraser, records deleted with an author's account, a suggested privacy policy section, and the WP-CLI commands `wp written-by-human export`, `verify` and `rebuild`.
