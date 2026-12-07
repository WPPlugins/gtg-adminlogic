=== GTG AdminLogic Lite ===
Contributors: markjgorrie
Tags: performance, diagnostics, database, troubleshooting
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.6
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Find performance problems, possible plugin overlap, database concerns and available PHP errors from your WordPress dashboard.

== Description ==

Published by Gorrie Technology Group, Inc. [Visit the official GTG AdminLogic product page](https://gorrie.us/adminlogic/).

GTG AdminLogic Lite examines how your WordPress site loads. It reports request timing, errors, active components, assets and database inventory so you can decide what to investigate.

GTG Intelligence summarizes the observations locally. GTG Adaptive Loading can test a participating integration's optional presentation callback on an exact public route. Approval requires current desktop and mobile verification. You can return to normal loading from the same screen.

Database inventory is read-only. The optional database cleanup is limited to expired test records created by this plugin. It previews the exact rows, requires administrator approval and keeps a recovery journal.

= Feature highlights =

* Measure public page response times and see which requests succeeded.
* Review active plugins, possible overlap, database health and available PHP error summaries.
* Use GTG Intelligence to prioritize the findings using observations collected locally.
* Test supported loading changes on an exact public route, with browser verification, administrator approval and a restore option.
* Export a sanitized JSON report for review or support.

== Screenshots ==

1. Home shows the assessment controls and the current site activity.
2. A saved assessment shows the measured pages and the findings to review.
3. Performance shows page response measurements and the available browser evidence.

== Installation ==

For an existing BlackBox installation, deactivate it before activating GTG AdminLogic Lite. Keep the earlier plugin files and a site backup until you have confirmed your saved analyses. To roll back, deactivate AdminLogic and reactivate the previous edition.

1. Upload the GTG AdminLogic ZIP using Plugins > Add New > Upload Plugin, then activate it.
2. Open GTG AdminLogic and choose Analyze My Website on Home. Progress and results appear below the button. Choose Resume if the dashboard asks for help.
3. Open Website Improvements to review opportunities and browser verification. Connect a compatible verifier you administer under Manage changes and browser verification.
4. After the current browser checks pass, select Approve tested change. Choose Restore normal loading under Manage changes and browser verification to undo the change.

If the earlier BlackBox preview is active, deactivate the preview in the `wpblackbox` plugin folder before activating the directory edition. Keep a backup of its data before changing installations.

== Frequently Asked Questions ==

= Does the plugin need an account or an external service? =

Local diagnostics, assessments, report exports and recovery run on your WordPress site. This edition provides local interpretation. It has no Cloud account or external AI setup.

An administrator may connect a compatible browser verifier they operate. The verifier connects to the site's HTTPS endpoint with a site-specific key. It receives the selected public route and short-lived trial material for replaying the approved check. It must be authorized to visit the site. Without a verifier the plugin keeps approval for verifier-dependent changes unavailable.

= What information is stored or shared? =

The plugin stores diagnostic observations and settings in the WordPress database. It makes same-site requests to measure public pages. Administrator exports are produced on request and can be reviewed before sharing. Browser verification is available only after an administrator configures a verifier. The directory edition does not send diagnostic evidence to a hosted Cloud or AI provider.

= What happens on deactivation or deletion? =

Deactivation stops the diagnostic agent and suspends native corrections so ordinary loading resumes. Saved scans are kept when the files are deleted unless you explicitly select their removal in Settings. The maintenance recovery journal is retained.

= Are all features available on multisite? =

Diagnostics are site-scoped. Native corrective approval and opt-in uninstall cleanup require a standard single site.

== Changelog ==

= 1.0.6 =
* Restore valid SQL for atomic scan state, policy history, maintenance and probe claims; document required direct database operations outside SQL strings.

= 1.0.5 =
* Clarify security checks and intentional diagnostic database and profiling operations for coding standards review.

= 1.0.4 =
* Preserve diagnostic measurements when configuration changes and retain stopped scan reports.
* Recognize generated Elementor cache activity without invalidating assessments.
* Improve scan progress, report timestamps, route validation and signed diagnostic evidence.
* Keep corrective authorization subject to existing verification requirements.

= 1.0.2 =
* Scope diagnostic cache headers, validate request inputs and verify the exact uninstall target.

= 1.0.1 =
* Rename the plugin to GTG AdminLogic Lite, preserve saved diagnostics and strengthen browser verification and administrator request handling.

= 1.0.0 =
* Show the installed version and grouped check activity in the dashboard.
* First public release version of the independently qualified Lite package.

= 0.8.18 =
* Restore the original GTG AdminLogic header and display the live progress of local website checks.

= 0.8.13 =
* Introduce GTG AdminLogic Lite and show possible plugin overlap in plain language.

= 0.8.12 =
* Use the current product name for saved opportunities and align installation instructions with the dashboard.

= 0.8.11 =
* Standardize current product, publisher and report branding.


= 0.8.8 =
* Keeps website analysis progress and results with the control that started the check.
* Adds plain-language priorities and a Website Improvements view with measured comparisons, safety status and approval.

= 0.8.3 =
* Initial directory candidate with local diagnostic assessment, reversible loading controls and a protected database inventory.
