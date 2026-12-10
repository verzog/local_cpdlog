# CPD logbook (local_cpdlog)

A continuing professional development (CPD) logbook for professional members, inside Moodle.
Members log CPD hours by category against courses they are enrolled in, attach evidence, and
submit entries for staff approval. Members see their own progress against
configurable targets; staff approve entries and report across all members.

The logbook, evidence, approvals, progress, staff reports and data deletion are complete. One-way
replication of CPD records with iMIS is planned but not built yet. See `docs/decisions.md` for the
agreed design decisions and the build plan.

## Contents

- [Requirements](#requirements)
- [Installing](#installing)
- [Setting up the plugin](#setting-up-the-plugin)
- [Capabilities](#capabilities)
- [Using the logbook (members)](#using-the-logbook-members)
- [Moodle App](#moodle-app)
- [Approving CPD (approvers)](#approving-cpd-approvers)
- [Staff reports](#staff-reports)
- [CPD snapshots](#cpd-snapshots)
- [Calendar and reminders](#calendar-and-reminders)
- [Upcoming CPD](#upcoming-cpd)
- [CPD from course completions](#cpd-from-course-completions)
- [CPD from the image blog](#cpd-from-the-image-blog)
- [Importing CPD history](#importing-cpd-history)
- [Sending CPD to iMIS](#sending-cpd-to-imis)
- [Testing against iMIS on sccadev](#testing-against-imis-on-sccadev)
- [Privacy and data deletion](#privacy-and-data-deletion)
- [Development and testing](#development-and-testing)
- [License](#license)

## Requirements

| Moodle | PHP |
|---|---|
| 5.1 | 8.2–8.4 |
| 5.2 | 8.3–8.4 |
| 5.3 LTS | 8.3–8.4 |

Moodle's cron must run regularly (every minute is recommended): approval notifications and
data deletions are carried out by background tasks.

## Installing

### Installing via uploaded ZIP file

Download `local_cpdlog-<tag>.zip` (for example `local_cpdlog-v0.1.0.zip`) from the
[Releases](https://github.com/verzog/local_cpdlog/releases) page. Do not use GitHub's
"Source code (zip)": its top folder is named after the repository, not `cpdlog`.

1. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.

### Installing manually

The plugin can also be installed by putting the contents of this directory in

    {your/moodle/dirroot}/local/cpdlog

On Moodle 5.1 and later, `{your/moodle/dirroot}` is the `public/` directory of the Moodle
checkout. Afterwards, log in to your Moodle site as an admin and go to _Site administration >
Notifications_ to complete the installation, or run

    $ php admin/cli/upgrade.php

to complete the installation from the command line.

### Upgrading

Replace the plugin files with the new version (keeping the same folder), then visit _Site
administration > Notifications_ or run `php admin/cli/upgrade.php`. Merging code into the
repository does not change a live site until the files are deployed and the upgrade has run.

## Setting up the plugin

Everything below is under _Site administration > Plugins > Local plugins > CPD logbook_ unless
stated otherwise. Do these once after installing, in this order.

### 1. Check the settings

Open _Settings_:

- **Maximum hours per entry** (default 40): the most hours one entry can claim.
- **Create CPD entries from course completions** (default on) and **Default category for course
  CPD** (default Educational activities): see
  [CPD from course completions](#cpd-from-course-completions).
- **Send CPD reminders** (default on) and **Reminder days** (default 60,14): remind members who
  are behind on their targets before a reporting period closes. See
  [Calendar and reminders](#calendar-and-reminders).
- **Show upcoming CPD** (default on), **Days ahead** (default 60), **Items in each list**
  (default 10), **Upcoming CPD from** (default Moodle) and the **iMIS connection**: see
  [Upcoming CPD](#upcoming-cpd).
- **Allow CPD data deletion** (default off): switches on the deletion tool described in
  [Privacy and data deletion](#privacy-and-data-deletion). Leave it off until it is needed.
- **Image blog** (only shown when the image blog plugin, `local_imageblog`, is installed): whether
  to copy its CPD hours into the logbook (default on) and which category to file them under
  (default Educational activities). See [CPD from the image blog](#cpd-from-the-image-blog).

### 2. Give staff their roles

Members need no role assignment: logging and viewing their own CPD is granted to the
authenticated user role by default. Site managers hold every staff capability except deletion.

For other staff, create a site-level role for each job:

1. Go to _Site administration > Users > Permissions > Define roles_ and add a role (for example
   "CPD approver") with context type _System_.
2. Allow the capabilities the job needs (see [Capabilities](#capabilities)). A typical set-up:
   - **CPD approver:** `local/cpdlog:approve`, plus `local/cpdlog:viewall` to see the staff reports.
   - **CPD administrator:** `local/cpdlog:manageperiods` and `local/cpdlog:viewall`.
   - **CPD data officer:** `local/cpdlog:deletedata`, given only to the few staff who handle
     deletion requests.
3. Assign the role to the staff under _Site administration > Users > Permissions > Assign system
   roles_.

### 3. Review the categories

Open _Categories_. Categories group CPD activities. The plugin starts with the three RACGP
activity types (Educational activities, Reviewing performance, Measuring outcomes), which can be
renamed, reordered, disabled or added to. Tick _Evidence required_ on a category to stop entries
in it being submitted without at least one evidence file. Categories are disabled rather than
deleted, so entries are never orphaned.

Tick _Allows external activities_ on a category to let members log activities in it that were
not Moodle courses, such as conferences or workshops. They name the activity and its provider
instead of choosing a course. External entries always need at least one evidence file before they
can be submitted, and approvers review them like any other entry.

### 4. Add reporting periods

Open _Reporting periods_ and add one for each CPD year or cycle, for example _2026_ from
01/01/2026 to 31/12/2026. Periods are whole days in the site timezone and cannot overlap. Members
can only log activities dated inside an open period.

Closing a period locks its entries and targets; it can be reopened. A period can be deleted only
while nothing refers to it. Each period's first and last days appear in the Moodle calendar
automatically (see [Calendar and reminders](#calendar-and-reminders)).

### 5. Set targets for each period

From _Reporting periods_, open a period's _Targets_. A target sets the hours required in that
period, for all members or for one cohort:

- Tick one category for a per-category minimum, several for a combined minimum, or none for a
  total across all categories.
- Everyone must meet the all-members targets; a member's cohort adds its own targets on top.

Cohorts are managed in Moodle under _Site administration > Users > Accounts > Cohorts_.

### 6. Resolve cohort conflicts

From _Reporting periods_, open a period's _Cohort conflicts_ (shown with the number still
unresolved). It lists members who are in more than one cohort with targets in that period. For
each, choose which cohort's targets to add, or none. Until a choice is made, only the all-members
targets apply to them. Check this page again whenever cohort membership changes.

### 7. Check notifications

Members are notified when an entry is approved, rejected or reversed, when a reporting period is
about to close and they are behind on their targets, and approvers when an entry is submitted.
They are sent as a popup and by email by default. Site defaults are under _Site administration >
General > Messaging > Notification settings_; each person can change their own in their
notification preferences.

### 8. Share the staff reports

The plugin adds two starting reports, _CPD entries_ and _CPD progress by member_, under _Site
administration > Reports > Report builder > Custom reports_. They are shown to the _CPD staff_
audience (users with `local/cpdlog:viewall`). See [Staff reports](#staff-reports).

## Capabilities

All capabilities are granted at site (system) level.

| Capability | What it allows | Given by default to |
|---|---|---|
| `local/cpdlog:viewown` | View own CPD logbook and progress | Authenticated user |
| `local/cpdlog:submit` | Log and submit own CPD entries | Authenticated user |
| `local/cpdlog:approve` | Approve, reject or reverse CPD entries | Manager |
| `local/cpdlog:viewall` | See all members' CPD in staff reports; download evidence | Manager |
| `local/cpdlog:manageperiods` | Manage categories, periods, targets and cohort conflicts | Manager |
| `local/cpdlog:sync` | Audit and import CPD history; see and resend what is sent to iMIS | Manager |
| `local/cpdlog:deletedata` | Permanently delete a member's CPD data | Nobody |

## Using the logbook (members)

Members open _My CPD logbook_ from their profile page (or `/local/cpdlog/index.php`).

### Progress

The logbook opens with the member's progress for the current reporting period: one bar per target
that applies to them, counting approved hours only, with hours still waiting for review shown
beside them. Earlier and later periods can be picked from the _Reporting period_ menu.

### Logging an activity

1. Choose _Log CPD activity_.
2. Pick the course (one the member is or was enrolled in, or has completed), the category, the
   date and the hours, and describe the activity. The date must fall in an open reporting period,
   and the hours are limited by the _Maximum hours per entry_ setting.
   For an activity outside Moodle, choose _External activity (not a Moodle course)_ and give the
   activity name and provider. Only categories that allow external activities accept these.
3. Attach evidence if needed: up to 5 files (PDF, Word or image). Categories marked _Evidence
   required_ need at least one file before the entry can be submitted.
4. Save. The entry is kept as a draft that the member can change or delete.
5. Submit the entry for review. A submitted entry cannot be changed by the member.

Evidence is private: only the member, staff with `local/cpdlog:viewall` and approvers can
download it, and files are always downloaded rather than opened in the browser.

### What happens next

- **Approved:** the hours count towards the member's targets.
- **Rejected:** the entry goes back to the member with the approver's reason, to edit and
  resubmit.
- **Reversed:** an approval made in error was withdrawn, with a reason. The entry stays in the
  logbook as reversed and no longer counts.

Entries copied from the image blog are shown read-only, marked _From the image blog_. Entries
imported from iMIS will be shown the same way once the iMIS link is built.

## Moodle App

Members can use their logbook in the official Moodle App. It needs no Premium subscription, no
custom menu item and no settings: once the plugin is installed, _My CPD logbook_ appears in the
app's main menu (under _More_) for everyone who has a logbook (`local/cpdlog:viewown`). Members
may need to log out of the app and back in, or pull down to refresh the site, the first time.

In the app, members can:

- see their progress against their targets, and choose another reporting period;
- see [upcoming CPD](#upcoming-cpd), mine or available;
- see their entries with their status, rejection or reversal reasons and evidence;
- log a new activity, or edit a draft or rejected entry, attaching evidence from the phone's
  camera, photos or files, then save it as a draft or submit it for review;
- submit or delete drafts.

The same rules apply as on the website, and the server checks them again. Descriptions are edited
as plain text in the app; one written on the website keeps its formatting unless it is changed in
the app.

**Offline:** the app keeps the last logbook it loaded, so members can still view it without a
connection. Logging, editing, submitting and deleting entries need a connection.

**For developers:** `db/mobile.php` adds the main menu item, `classes/output/mobile.php` builds
the screens from the templates in `templates/mobileapp/` and the scripts in `mobileapp/`, and the
app saves entries through the web services `local_cpdlog_save_entry`, `local_cpdlog_submit_entry`
and `local_cpdlog_delete_entry`, which are added to the Moodle mobile web service. Anything a member
or staff member typed is passed to the app as data, never written into a template, because the
app compiles templates as Angular code.

## Approving CPD (approvers)

Approvers review submitted entries under _Approval queue_ (`/local/cpdlog/admin/review.php`),
oldest submission first. Each entry shows the member, activity, hours, description and evidence.

- **Approve** an entry, or **reject** it with a reason the member sees.
- **Approve several:** tick up to 50 entries on a page and approve them together.
- **Reverse** an approval made in error from the _Approved entries_ tab, with a reason. Reversal
  is final.

Approvers cannot review their own entries, or entries in a closed period. If two approvers act on
the same entry at once, only the first action counts; the second approver is asked to try again
and then sees that the entry has already been reviewed.

## Staff reports

Two Report Builder sources are provided under _Site administration > Reports > Report builder >
Custom reports_:

- **CPD entries**: one row per entry, with the member, date, category, course, hours and status.
- **CPD progress**: one row per member per target that applies to them, with the required,
  approved and pending hours, whether the target is met and the percentage reached. Members are
  included when they logged CPD in the period or belong to a cohort with targets in it.

Both can be filtered by cohort, by any custom user profile field, and by period, category, status
or whether a target is met, and exported like any custom report. Staff with Report Builder editing
rights can copy the starting reports or build new ones from these sources.

## CPD snapshots

The logbook total shown everywhere is worked out from a member's entries each time it is displayed,
so it always reflects the entries as they stand now, iMIS imports included. A _snapshot_ writes that
total down at a moment as a compliance record that does not change afterwards, even if entries are
later edited, reversed or removed. Each snapshot records a member's approved hours in each category
for a reporting period.

- **Automatically:** closing a reporting period (_Periods_, the lock action) freezes every member
  who has approved CPD in it. Closing, reopening and closing a period again does not freeze anyone a
  second time for that close.
- **On demand:** staff who can manage periods open _CPD snapshots_, choose a period and press **Take
  snapshot now** to freeze everyone in it there and then — for example to issue a certificate before
  a period closes. The page lists every snapshot taken for the period, with who was frozen, when and
  how.

Snapshots are kept as compliance records: a privacy deletion request leaves them in place, and they
are removed only by the CPD data deletion tool, which deletes a member's snapshots with the rest of
their CPD data.

## CPD from course completions

Moodle courses can award CPD when members complete them, but nothing reaches a logbook until an
approver releases it:

1. In a course's settings, under _CPD logbook_, a manager sets **CPD hours (<category>)** for each
   CPD category the course awards — for example _CPD hours (Educational Activities)_,
   _(Reviewing Performance)_ and _(Measuring Outcomes)_. A course can award several categories at
   once; leave a category blank, or 0, for none. These fields are locked, so only managers can
   change them, and the plugin keeps one per CPD category.
2. When members complete the course (by Moodle course completion), they wait on the course's
   release checklist. Past completions are included.
3. An approver (`local/cpdlog:approve`) opens _CPD courses_, follows _Release completions_ for a
   course, ticks members (or uses the select-all box) and presses **Release to CPD logbooks**. Each
   member gets one approved entry per awarded category, dated on their completion date, with the
   approver recorded as its reviewer, and is told in a single notice listing every category awarded.
4. To keep someone's completion out of their logbook, tick them and press **Exclude**. Excluded
   members are listed below the checklist with who excluded them and when, and can still be
   released later.

Completions dated outside every open reporting period cannot be ticked until a period covers them.
Each completion is released at most once, even if the member later deletes the entry. Completions
made before staff deleted a member's CPD data are not offered again.

The daily task _Tell approvers about course completions waiting to be released_ sends approvers one
notice listing each course and how many completions wait, but only when new ones have arrived
since the last notice.

_CPD courses_ (under the CPD logbook settings, for staff with `local/cpdlog:viewall`) lists every
course that awards CPD, with its hours, category, how many completions have been released and how
many are waiting. Untick _Settings > Release course completions to CPD logbooks_ to switch it off.

## Calendar and reminders

**Calendar.** Every reporting period puts two site events in the Moodle calendar: _CPD reporting
period … opens_ on its first day and _CPD reporting period … closes_ on its last day. They follow
the period: renaming it or changing its dates moves them, and deleting it removes them. Nobody can
edit or delete them in the calendar itself. They show to everyone who can view a CPD logbook.

**Reminders.** The daily task _Send CPD reminders before a reporting period closes_ reminds
members who have not yet met all their targets in an open period:

- **When:** the set number of days before the period's last day, from _Settings > Reminder days_
  (default 60 and 14 days). If reminders start late, only the latest one due is sent, not every
  one at once.
- **Who:** members as the staff reports count them, that is anyone who logged CPD in the period
  or belongs to a cohort with targets in it, and only those with a target not yet met.
  Suspended and deleted accounts are skipped. Each member gets each reminder at most once.
- **What:** a notification (popup and email unless the member changes their preferences) naming
  the period, its closing date, and each unmet target with the hours approved so far and any
  waiting for review, with a link to the logbook.
- **Switching off:** untick _Settings > Send CPD reminders_.

A log of the reminders sent is kept so none is sent twice. It is part of the member's data for
privacy requests and, unlike CPD entries, is removed when the member asks for their data to be
deleted or when staff delete their CPD data.

## Upcoming CPD

Members' logbooks, on the website and in the Moodle App, list the CPD coming up in the next 60
days, with a switch between two lists:

- **Mine:** what is coming up in courses that award CPD (those with _CPD hours_ set) that the member
  is enrolled in: the course starting, and course events in it.
- **Available:** the same for the other visible courses that award CPD, so members can find CPD to
  enrol in. Hidden courses are never listed.

Category events (added in the calendar for a course category) are listed too, under _Mine_ when the
member takes a CPD course in that category, and otherwise under _Available_. Each item shows its
date (and time for events), the course, its CPD hours and category, and links to the course, or for
a category event to the calendar. Events that started earlier today stay listed all day.

Settings, under _Upcoming CPD_: switch it off, choose how many days ahead it looks (1 to 366) and how
many items each list shows (1 to 50, default 10). The list is cached for up to 15 minutes, so a new
course or event can take that long to appear; enrolling counts at once.

**From iMIS.** _Upcoming CPD from_ chooses Moodle (the default), iMIS events, or both. iMIS events
come from the iMIS Events API with their CPD hours from each event's _CPD Hours_ panel (`EventCPD`):
Education, Reviewing Performance and Measuring Outcomes hours count towards the logbook's EA, RP and
MO categories. Only active, published events that are not templates are listed and, by default,
only those with CPD hours. An event is under _Mine_ when the member is registered for it in iMIS.
Each event links to its iMIS page.

- **Connection:** when the Membership Bridge (`local_membershipbridge`) has its REST connection set,
  the logbook uses it, with the same service account. Otherwise fill in _iMIS connection_ in the
  settings: the iMIS site address and a dedicated service account with the RemoteService role and
  read access to events. Members are matched to iMIS by the Membership Bridge's member ID setting,
  or else by their ID number.
- **Refresh:** the scheduled task _Read upcoming CPD events from iMIS_ reads the events every 15
  minutes, so pages do not wait on iMIS. Each member's registrations are checked when they view the
  list and kept for 15 minutes. If iMIS cannot be read, the list shows the Moodle items only.
- The logbook only reads from iMIS here; it never writes.

The sources sit behind their own interface (`local_cpdlog\local\upcoming\source`).

## CPD from the image blog

When the image blog plugin (`local_imageblog`) is installed, the CPD hours members earn on its
clinical cases are copied into their logbooks every 15 minutes by the scheduled task _Copy CPD
hours from the image blog_:

- **What is copied:** hours for submitting a diagnosis, the best-diagnosis bonus and reading a
  revealed outcome, one entry per case and reason.
- **How it appears:** as an approved entry, so it counts towards targets straight away. It has no
  course (the course column reads _Image blog_), its description names the case and the reason,
  and it is read-only.
- **Category:** set under _Settings > Category for image blog CPD_ (default Educational
  activities). Changing it affects entries copied from then on. Only enabled categories are used;
  if the chosen one is disabled, entries go to Educational activities.
- **Past awards:** the first run copies every award made before the logbook was connected.
- **Dates:** an entry is dated when the hours were awarded. An award dated outside every
  reporting period is copied once a period covering its date is added.
- **Changes:** the image blog stays in charge. If it changes an award's hours, the entry follows;
  if it withdraws an award, the entry is reversed and stops counting; if the award comes back, so
  does the entry, dated when it came back.
- **Switching off:** untick _Copy CPD hours from the image blog_. Entries already copied stay.

## Importing CPD history

CPD history held in iMIS, or in a CSV file from any other system, can be brought into members'
logbooks. Nothing is ever written back to the source.

**Set up** (_Settings > Import settings_):

1. **Source.** For iMIS, an IQA that returns members' CPD history (_iMIS IQA_), with "Available via
   REST API" ticked and an optional first prompt for the member ID. It uses the same iMIS connection
   as [upcoming CPD](#upcoming-cpd). For a CSV file, nothing: the file is uploaded when auditing.
2. **Mapping.** Name the source's columns: member ID, a key that identifies each record for good,
   the date, and the hours column for each logbook category, one per line such as
   `EA=EducationPoints`. Title, provider and description are optional. Each category with hours on
   a record becomes its own entry. _Show source fields_ on the import page lists the columns the
   IQA or file has, and the fields of an iMIS business object (_iMIS business object_, by default
   `CPDLogbook`), so the names need not be guessed.
3. **Match members by:** the iMIS ID (as the Membership Bridge finds it, else the ID number), or the
   ID number, username or email address. A record only counts for a member when it matches exactly
   one active user.

**Audit and import** (_Import CPD history_, for staff with `local/cpdlog:sync`). Choose iMIS or a
CSV file, everyone or one member, and run an audit. It changes nothing, and lists each record as:

- **New:** can be imported.
- **Conflict:** looks like an entry already in the logbook (same member, day, category and hours).
- **Changed:** imported before, but the source now differs. Listed only; the entry is not changed.
- **Unmatched:** no single member, no reporting period covering the date, no hours, an unreadable
  date, an unknown category, or a member whose CPD data was deleted.
- **Already imported** and **Skipped** (a conflict staff skipped before).

_Import N new records_ then adds the new records as approved entries, in closed periods too, marked
_From iMIS_ or _From an import_. Only the source can change them. _Import conflicts_ lists the
conflicts, each as last audited: _Import anyway_ if it is a different activity,
_Skip_ if it is the same one. A skipped record stays skipped in later audits. Audits are kept for
90 days; decisions on conflicts are kept for good.

**Nightly** (_Nightly import from iMIS_, off by default). The task _Audit and import CPD history from
iMIS_ audits every member each night. While _Dry run_ is ticked (the default) it only audits, so the
results can be checked first; otherwise it imports the new records. Conflicts always wait for staff.

## Sending CPD to iMIS

Approved entries logged in Moodle, including course completions released by staff, can be sent to
iMIS. Entries that came from iMIS, the image blog or an import are never sent.

**Set up** (_Settings > Push settings_). Sending is off, and dry run is on, by default.

- **Write to:** a business object holding members' CPD (SCCA's `CPDLogbook` by default) or iMIS
  Activity records. It uses the same iMIS connection as [upcoming CPD](#upcoming-cpd); the service
  account needs write access to the chosen object.
- **Fields** (for a business object), defaulting to SCCA's `CPDLogbook`: member ID (`ID`), date
  (`ActivityDate`), title (`CourseTitle`), hours per category (`EA=EducationHours`,
  `RP=ReviewingPerformanceHours`, `MO=MeasuringOutcomesHours`), the origin type and reference
  (`OriginatingReferenceType` = `MOODLE`, `OriginatingReferenceValue` = `cpdlog:` and the entry's id),
  and fixed values (`SCCAActivity=1`, which SCCA's member logbook IQA needs to list the row).
- **Activity records** get every Activity column: the activity type set here, the hours in `UNITS`
  and `UF_4`, the category short name in `CATEGORY`, the origin type in `SOURCE_CODE` and the
  reference in `NOTE_2`.

**What happens.** Approving an entry queues it, and a background task sends it, creating its row in
iMIS and keeping the row's key. Reversing an approved entry updates that row: its hours become 0 and
its title starts "Reversed:", even if it is reversed while its row is still being created. Rows in
iMIS are never deleted. An existing row is always changed where it was written, even after the
settings change. A failed send is retried up to five times, then waits for staff. Switching sending
off stops queued sends too; they wait to be sent again. If iMIS creates a row without saying its
key, the entry is never sent again, so no second row is made; make later changes in iMIS by hand.

**Send CPD to iMIS** (staff with `local/cpdlog:sync`) lists entries by status: failed, not sent
(with the reason, such as no iMIS ID), dry run (with the body that would be sent), waiting and
sent. _Send again_ sends one entry or all those shown. Check the dry-run bodies on sccadev, then
untick _Dry run_ and send them again.

Rows Moodle wrote are never imported back: the import skips rows whose key matches one Moodle
created, or whose origin column (_Origin column_ in the import settings, such as
`OriginatingReferenceType`) holds the push's origin type. Deleting a member's CPD data in Moodle
does not delete their rows in iMIS.

## Testing against iMIS on sccadev

Work through this on sccadev before switching anything that talks to iMIS on in production. Do the
parts in this order: each one builds confidence for the next, and only the last one writes to
iMIS. Tick each item as you go, and note anything unexpected (the reason on _Send CPD to iMIS_, a
dry-run body, a screenshot) before moving on.

Background tasks can be run straight away instead of waiting for cron, from the Moodle directory:

```
php admin/cli/adhoc_task.php --execute
php admin/cli/scheduled_task.php --execute='\local_cpdlog\task\refresh_imis_events'
php admin/cli/scheduled_task.php --execute='\local_cpdlog\task\import_nightly'
```

### 1. Before you start

- [ ] The Moodle site is upgraded to this version and cron runs (or tasks are run by hand, as above).
- [ ] The iMIS connection points at **sccadev, not production**: _Settings > iMIS connection_, or
      the Membership Bridge's REST base URL when the bridge is installed (the logbook uses it then).
- [ ] sccadev was cloned from production and its integrations still point at the production ATS
      host. In iMIS, check _RiSE > Process automation_ for anything that runs when a CPDLogbook row
      or an activity is added, and switch it off or confirm it is harmless.
- [ ] The service account is a dedicated iMIS user with the RemoteService role: read access to
      events, EventCPD and the IQAs used, and write access to CPDLogbook (needed for part 4 only).
- [ ] Two or three throwaway test members exist in both systems. Each Moodle account's ID number
      (or the Membership Bridge's member ID field) holds the member's iMIS ID.
- [ ] Everything starts off: _Send approved CPD to iMIS_ unticked with _Dry run_ ticked, _Nightly
      import from iMIS_ unticked, and _Upcoming CPD from_ set to Moodle.

### 2. Upcoming CPD from iMIS (reads only)

- [ ] Set _Upcoming CPD from_ to "Moodle and iMIS", then run the task _Read upcoming CPD events
      from iMIS_. It reports how many events it read; an error here means the connection or account
      is wrong.
- [ ] The count matches the active, published events with CPD hours in the next year in iMIS.
- [ ] Register a test member for an event in iMIS. On their logbook, the event shows under
      _Mine_, other events under _Available_, with the hours and categories from the event's _CPD
      Hours_ panel, and the link opens the event's iMIS page.
- [ ] Cancel that registration in iMIS, then wait 15 minutes (or purge caches). The event moves to
      _Available_. **If it stays under _Mine_, cancelled registrations still come back from iMIS:
      report it before going further.**
- [ ] Repeat with a waitlist-only registration. It should not count as _Mine_ either.
- [ ] Untick _Only iMIS events with CPD hours_ and check events without hours appear too; tick it
      again if they should not.

### 3. Importing CPD history (reads only)

- [ ] Build the history IQA in iMIS from CPDLogbook, with _Available via REST API_ ticked and an
      optional first prompt for the member ID. Suggested columns: `ID`, a key made of
      `ID + '|' + Ordinal` named `Key`, `ActivityDate`, `CourseTitle`, `EducationHours`,
      `ReviewingPerformanceHours`, `MeasuringOutcomesHours` and `OriginatingReferenceType`. Use
      CPDLogbook's own `ReviewingPerformanceHours`, not the event's `ReviewingPerformancePoints`
      that the member logbook IQA shows as RP(new).
- [ ] In _Import settings_, enter the IQA's path, then press _Show source fields_ on _Import CPD
      history_ and check the columns are listed.
- [ ] Fill in the mapping: member ID `ID`, key `Key`, date `ActivityDate`, title `CourseTitle`, hours
      `EA=EducationHours`, `RP=ReviewingPerformanceHours`, `MO=MeasuringOutcomesHours`, origin column
      `OriginatingReferenceType`, and match members by iMIS ID.
- [ ] Audit **one test member** (enter their iMIS ID). The _New_ count matches their CPDLogbook rows
      with hours, and any _Unmatched_ rows have a reason that makes sense (no reporting period
      covering the date, for example).
- [ ] Press _Import_, run the background tasks, and check the member's logbook: the entries show
      _From iMIS_, cannot be edited, and count towards their targets.
- [ ] Audit the same member again: everything is _Already imported_.
- [ ] Change one of their rows' hours in iMIS and audit again: it shows _Changed_, and the logbook
      entry is not changed.
- [ ] Add two new rows for the member in CPDLogbook, and log a matching entry in Moodle for each
      (same day, category and hours). Use new rows: rows already imported are listed as _Already
      imported_ and never checked for conflicts. Audit again: both are listed on _Import
      conflicts_. Try _Skip_ on one and _Import anyway_ on the other.
- [ ] Only then audit everyone, and review the counts and a sample of each tab before importing.
- [ ] To use the nightly import, tick _Nightly import from iMIS_ with _Dry run_ still ticked. Check
      the next morning's audit on the import page, then untick _Dry run_ once it looks right.

### 4. Sending CPD to iMIS (writes)

- [ ] In _Push settings_, check the defaults match CPDLogbook: `ID`, `ActivityDate`, `CourseTitle`,
      the three hours fields, `OriginatingReferenceType` = `MOODLE`, `OriginatingReferenceValue`, and
      `SCCAActivity=1`.
- [ ] Tick _Send approved CPD to iMIS_, leaving _Dry run_ ticked.
- [ ] As a test member, log an entry; approve it as an approver; run the background tasks.
- [ ] On _Send CPD to iMIS_, the _Dry run_ tab lists it. Open its body and check the member's iMIS
      ID, the date, the title, the hours in the right category's field (0 in the others), the origin
      `MOODLE`, the reference `cpdlog:` and the entry's id, and `SCCAActivity`.
- [ ] Untick _Dry run_, press _Send again_ and run the background tasks. The entry moves to _Sent_
      with its iMIS row key (`ID|Ordinal`).
- [ ] In iMIS, the row is on the member's CPD logbook with the right date, title and hours, and
      shows in the member logbook IQA.
- [ ] Reverse the entry in Moodle and run the tasks. In iMIS the row's hours are now 0 and its title
      starts "Reversed:". The row is still there.
- [ ] Release a course completion (a course with _CPD hours_ set) for a test member and check it is
      sent too. Then check the member's CPD totals in iMIS: if iMIS already counts that course
      through the Membership Bridge's completion record, the hours are counted twice, so agree with
      SCCA whether released completions should be sent.
- [ ] Approve an entry for a test member without an iMIS ID: it shows under _Not sent_ with the
      reason.
- [ ] Put a wrong field name in _Hours fields_, approve another entry and run the tasks: it shows
      under _Failed_ with iMIS's reason. Put the right name back and press _Send again_.
- [ ] Audit the test member's history again (part 3): the rows Moodle wrote are _Already imported_,
      with the reason "Written to iMIS by Moodle", and are not imported back.

### 5. Afterwards

- [ ] Remove the test rows from CPDLogbook in iMIS by hand. Deleting the test members' CPD data in
      Moodle does not touch iMIS.
- [ ] Note the results, and anything still to settle with SCCA.
- [ ] In production, switch on in the same order: upcoming CPD from iMIS, then the import (audit
      first, nightly in dry run), then sending (dry run first). Point the iMIS connection at
      production only when you get there.

## Privacy and data deletion

CPD records are retained compliance records and are never deleted automatically. The privacy
provider exports a member's CPD data on request, but deletion requests, expired-context clean-up
and account deletion leave CPD records in place. Reject or hand-process CPD deletion requests
under _Site administration > Users > Privacy and policies > Data requests_, and delete a member's
CPD data with the deletion tool:

1. A site administrator switches on _Allow CPD data deletion_ in the CPD logbook settings, and
   gives the `local/cpdlog:deletedata` capability (held by no role by default) to the staff who
   handle deletion requests.
2. Under _Delete member CPD data_, find the member by exact username or email address.
   - If the member's Moodle account has already been deleted, tick _Look for a deleted account_
     and enter their original username, original email address or user ID. Moodle keeps a deleted
     account's CPD data, so it can still be removed here.
   - Only an identifier that matches exactly one account is accepted, so the wrong member cannot
     be picked. If several deleted accounts match, use the user ID.
3. Check what will be removed, then confirm by typing the member's username (or, for a deleted
   account, its user ID).
4. The deletion runs in the background within a few minutes. It removes all the member's entries,
   evidence files, cohort choices and compliance snapshots, and clears their name from records
   where they acted as staff.
   It cannot be undone; export the member's data first with the data privacy tool if a copy is
   needed.

Each deletion is listed on the same page and logged as a _Member CPD data deleted_ event. Switching
the setting off again stops new deletions and cancels any that are queued; switching it back on
does not restart them. Image blog hours the member had when the deletion ran are not copied back;
hours they earn afterwards are.

## Development and testing

The plugin follows the Moodle coding style and is checked on every push by GitHub Actions
(`.github/workflows/moodle-ci.yml`, which calls the shared workflow in
[verzog/moodle-ci-workflows](https://github.com/verzog/moodle-ci-workflows)) with
[moodle-plugin-ci](https://moodlehq.github.io/moodle-plugin-ci/) across Moodle 5.1 to 5.3: PHP lint,
code style, PHPDoc, Mustache, PHPUnit and Behat.

To run the tests locally in a Moodle checkout with the plugin installed:

    $ php admin/tool/phpunit/cli/init.php
    $ vendor/bin/phpunit --testsuite local_cpdlog_testsuite
    $ php admin/tool/behat/cli/init.php
    $ vendor/bin/behat --config {behat_dataroot}/behatrun/behat/behat.yml --tags=@local_cpdlog

## License

Copyright © 2026 Vernon Spain.

This program is free software: you can redistribute it and/or modify it under the terms of the
GNU General Public License as published by the Free Software Foundation, either version 3 of the
License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without
even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU
General Public License for more details.

You should have received a copy of the GNU General Public License along with this program (see
`LICENSE`). If not, see <https://www.gnu.org/licenses/>.
