=== Assidua ===
Contributors: mpalmade
Tags: qualiopi, learndash, tutor lms, learnpress, training
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Proof of training, peace of mind: attendance, results and follow-up reports per session, from your LMS data (LearnDash, Tutor LMS, LearnPress).

== Description ==

Assidua helps French training organisations produce, session by session, the evidence of follow-up and completion of their online courses that Qualiopi auditors ask for: who did what, for how long, with which results, and which follow-ups were made.

Reports are built from the data already recorded by your LMS. The plugin only reads this data: it never changes it.

The user interface is in French.

= Supported LMS =

* LearnDash (groups can be imported as sessions in one click)
* Tutor LMS
* LearnPress 4

Several LMS can run on the same site: each session keeps its own.

= Features (free) =

* **Sessions**: courses, dates, delivery mode (e-learning, blended, classroom with LMS support), planned hours and learners. LearnDash groups can be imported in one click.
* **Attendance report** step by step: first access, completion, time (read from the timer already used on your site, such as Uncanny Toolkit). The report shows the time as recorded; it cannot be edited.
* **Results report**: pre-test, module quizzes, post-test, progress, satisfaction survey. Quiz types are detected from configurable keywords, or set quiz by quiz.
* **Completion rate** and hours completed versus planned hours, with the calculation method shown.
* **Learners to contact**: learners behind the session schedule, spotted automatically.
* **Setup wizard** on first launch.
* **Permissions**: a "Responsable pédagogique" role and a dedicated capability give access to the reports without administrator rights.

= Assidua Pro =

A paid version, sold on getassidua.com, adds:

* **Exports**: session Excel workbook (with a sheet mapping the data to Qualiopi indicators), results report, individual attendance reports and attendance sheet in PDF, with your colours and logo.
* **Built-in activity timer**: counts only while the page is visible and the learner has been active recently; no double counting across tabs. Active days and logins.
* **Traceability log**: follow-ups logged (date, channel, answer), dropouts declared with their cause, steps validated by hand in the LMS and time corrections (added to the log, the measured time is kept), all with a mandatory reason, author and date. Actions made directly in the LMS are logged too.
* **Automatic e-mail reminders** on fixed days and after a period of inactivity, off by default, with a preview that sends nothing.
* E-mail support.

= What the plugin does not do =

It does not replace your quality process and does not guarantee Qualiopi certification. It provides evidence from your own data; the auditor judges its relevance.

= Privacy =

The free version reads the data recorded by your LMS and stores no additional tracking data. With Assidua Pro and its timer switched on, the plugin stores, on your site only, the active time of logged-in learners on course pages, their login days and last activity. No learner data is sent to any external service. A suggested text is added to your privacy policy guide (Settings > Privacy).

= External services =

Assidua uses the Freemius SDK to manage licences and updates of Assidua Pro.

* **Free version**: on activation, you may choose to share basic technical information (WordPress, PHP and plugin versions, site address, administrator e-mail) with Freemius to help improve the plugin. Nothing is sent if you skip this screen.
* **Assidua Pro**: activating a licence sends the licence key, the site address and the administrator name and e-mail to Freemius, and the site then checks for Pro updates.

No learner data (progress, time, results) is ever sent. Freemius terms of service: https://freemius.com/terms/ ; privacy policy: https://freemius.com/privacy/

== Installation ==

1. Install and activate your LMS (LearnDash, Tutor LMS or LearnPress).
2. Install the plugin from Plugins > Add New, or upload the zip file, then activate it.
3. The setup wizard opens: LMS, organisation (name, training declaration number, logo, colours), sessions, quiz types and time source. Every screen can be skipped; everything can be changed later in "Assidua > Réglages".
4. Create your sessions (menu "Sessions") or import your LearnDash groups, then open "Assidua > Relevés".

== Frequently Asked Questions ==

= Is my LMS data modified? =

No. The free version only reads your LMS data.

Assidua Pro adds one optional action that writes to the LMS: validating a step by hand for a learner (for example after a technical problem). It requires a reason and is recorded in the log. Pro time corrections never change the measured time: they are added to the log.

= I already use the Uncanny Toolkit Pro timer. =

Its history is read and shown in the reports. If you later add the Assidua Pro built-in timer, you choose which time is shown: Assidua's, Uncanny's, the larger of the two step by step, or their sum.

= What happens when I delete the plugin? =

By default the plugin's data (sessions, settings, and with Assidua Pro the measured times and the log) stays in the database: they are evidence you may need to keep. Tick "Supprimer les données de l'extension quand elle est supprimée" in the settings to erase them. LMS data is never deleted.

= Do automatic reminders (Assidua Pro) start on their own? =

No. They are off after installing Assidua Pro. A preview shows who would receive a reminder before you switch them on.

== Screenshots ==

1. Session summary: completion rate, hours completed versus planned hours, pre-test and post-test averages (active days, logins, dropouts and follow-ups: Assidua Pro).
2. Attendance report step by step: first access, completion date and active time (time corrections shown beside the measured time: Assidua Pro).
3. Learners to contact: progress behind the session calendar, last activity and days left (logged follow-ups: Assidua Pro).
4. Follow-ups and dropouts (manual and automatic, including inactivity reminders) and the tamper-evident correction log (Assidua Pro).
5. Individual attendance report in PDF, with your organisation's name and colours, ready to sign (Assidua Pro).
6. Excel workbook: mapping of the evidence to the Qualiopi indicators (V10 reading guide) (Assidua Pro).
7. Sessions from LearnDash, Tutor LMS and LearnPress on the same site.
8. Setup wizard: quiz type detection previewed for every course of every active LMS.
9. Built-in active time tracker settings (Assidua Pro).

== Changelog ==

= 1.0.3 =
* Posted form data is sanitized as soon as it is read, before being saved or passed to action hooks.

= 1.0.2 =
* The free version contains no Pro code and no licence check: writing to the log (time corrections, manual validations, follow-ups, dropouts) and validating steps in the LMS are now part of Assidua Pro only.
* All admin output is escaped.
* Readme: free and Pro features described more precisely.

= 1.0.1 =
* Admin styles and scripts are now loaded with the WordPress enqueue functions (no inline style or script tags). Setup notice limited to Assidua screens and the Plugins screen, and dismissible.

= 1.0.0 =
* First public release: session attendance, results and follow-up reports for LearnDash, Tutor LMS and LearnPress; Assidua Pro adds exports, built-in timer, traceability and automatic reminders.

= 1.0.0-rc6 =
* Excel workbook: Qualiopi sheet in indicator order, no duplicate rows. Assidua icon on Freemius screens.

= 1.0.0-rc5 =
* Freemius SDK (licences, Pro updates). "Activate my licence" button in Assidua screens when the Pro version is installed without a licence. Agency plan: 10 sites.

= 1.0.0-rc4 =
* Free version and Assidua Pro: exports, built-in timer, traceability and automatic reminders move to Assidua Pro.

= 1.0.0-rc3 =
* The daily reminder task is only scheduled while automatic reminders are switched on.

= 1.0.0-rc2 =
* The plugin is now called Assidua (new slug, prefix and text domain).
* Fix: PDF exports failed on any server other than the development one (font path stored in the font metrics).

= 1.0.0-rc1 =
* First release candidate: LearnDash, Tutor LMS, LearnPress; sessions; attendance and results reports; built-in timer; Excel and PDF exports; manual and automatic follow-ups (fixed days, inactivity); setup wizard.
