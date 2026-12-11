<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Admin settings and management pages for the CPD logbook plugin.
 *
 * @package    local_cpdlog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('localplugins', new admin_category('local_cpdlog', new lang_string('pluginname', 'local_cpdlog')));

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_cpdlog_settings', new lang_string('settings', 'local_cpdlog'));
    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/maxhoursperentry',
            new lang_string('maxhoursperentry', 'local_cpdlog'),
            new lang_string('maxhoursperentry_desc', 'local_cpdlog'),
            '40',
            PARAM_FLOAT
        ));
        $enabledeletion = new admin_setting_configcheckbox(
            'local_cpdlog/enabledeletion',
            new lang_string('enabledeletion', 'local_cpdlog'),
            new lang_string('enabledeletion_desc', 'local_cpdlog'),
            0
        );
        // Switching deletion off cancels queued deletions at once.
        $enabledeletion->set_updatedcallback([\local_cpdlog\local\data_deleter::class, 'setting_updated']);
        $settings->add($enabledeletion);

        // CPD entries created, for approval, when members complete courses that award CPD.
        $settings->add(new admin_setting_configcheckbox(
            'local_cpdlog/completionenabled',
            new lang_string('completionenabled', 'local_cpdlog'),
            new lang_string('completionenabled_desc', 'local_cpdlog'),
            1
        ));

        // Reminders before a reporting period closes, to members with targets not yet met.
        $settings->add(new admin_setting_configcheckbox(
            'local_cpdlog/remindersenabled',
            new lang_string('remindersenabled', 'local_cpdlog'),
            new lang_string('remindersenabled_desc', 'local_cpdlog'),
            1
        ));
        $reminderdays = new admin_setting_configtext(
            'local_cpdlog/reminderdays',
            new lang_string('reminderdays', 'local_cpdlog'),
            new lang_string('reminderdays_desc', 'local_cpdlog'),
            '60,14',
            '/^\s*\d+(\s*,\s*\d+)*\s*$/'
        );
        $settings->add($reminderdays);

        // Upcoming CPD on members' logbooks.
        $settings->add(new admin_setting_heading(
            'local_cpdlog/upcomingheading',
            new lang_string('upcoming', 'local_cpdlog'),
            new lang_string('upcomingheading_desc', 'local_cpdlog')
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_cpdlog/upcomingenabled',
            new lang_string('upcomingenabled', 'local_cpdlog'),
            new lang_string('upcomingenabled_desc', 'local_cpdlog'),
            1
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/upcomingdays',
            new lang_string('upcomingdays', 'local_cpdlog'),
            new lang_string('upcomingdays_desc', 'local_cpdlog'),
            \local_cpdlog\local\upcoming::DEFAULT_DAYS,
            '/^([1-9]\d?|[12]\d\d|3[0-5]\d|36[0-6])$/'
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/upcominglimit',
            new lang_string('upcominglimit', 'local_cpdlog'),
            new lang_string('upcominglimit_desc', 'local_cpdlog'),
            \local_cpdlog\local\upcoming::DEFAULT_LIMIT,
            '/^([1-9]|[1-4]\d|50)$/'
        ));

        $settings->add(new admin_setting_configselect(
            'local_cpdlog/upcomingsource',
            new lang_string('upcomingsource', 'local_cpdlog'),
            new lang_string('upcomingsource_desc', 'local_cpdlog'),
            \local_cpdlog\local\upcoming::SOURCE_MOODLE,
            [\local_cpdlog\local\upcoming::class, 'get_source_choices']
        ));

        // The iMIS connection, used only when the Membership Bridge's is not set.
        $settings->add(new admin_setting_heading(
            'local_cpdlog/imisheading',
            new lang_string('imisheading', 'local_cpdlog'),
            new lang_string('imisheading_desc', 'local_cpdlog')
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/imisbaseurl',
            new lang_string('imisbaseurl', 'local_cpdlog'),
            new lang_string('imisbaseurl_desc', 'local_cpdlog'),
            '',
            PARAM_URL
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/imisusername',
            new lang_string('imisusername', 'local_cpdlog'),
            new lang_string('imisusername_desc', 'local_cpdlog'),
            '',
            PARAM_RAW_TRIMMED
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            'local_cpdlog/imispassword',
            new lang_string('imispassword', 'local_cpdlog'),
            new lang_string('imispassword_desc', 'local_cpdlog'),
            ''
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/imistimeout',
            new lang_string('imistimeout', 'local_cpdlog'),
            new lang_string('imistimeout_desc', 'local_cpdlog'),
            \local_cpdlog\local\imis\connection::DEFAULT_TIMEOUT,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_cpdlog/imiseventurl',
            new lang_string('imiseventurl', 'local_cpdlog'),
            new lang_string('imiseventurl_desc', 'local_cpdlog'),
            \local_cpdlog\local\upcoming\imis_source::DEFAULT_EVENT_URL,
            PARAM_RAW_TRIMMED
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_cpdlog/imiscpdonly',
            new lang_string('imiscpdonly', 'local_cpdlog'),
            new lang_string('imiscpdonly_desc', 'local_cpdlog'),
            1
        ));

        // CPD hours from the image blog appear only when that plugin is installed.
        if (\local_cpdlog\local\imageblog_sync::is_installed()) {
            $settings->add(new admin_setting_heading(
                'local_cpdlog/imageblogheading',
                new lang_string('imageblog', 'local_cpdlog'),
                new lang_string('imageblogheading_desc', 'local_cpdlog')
            ));
            $settings->add(new admin_setting_configcheckbox(
                'local_cpdlog/imageblogenabled',
                new lang_string('imageblogenabled', 'local_cpdlog'),
                new lang_string('imageblogenabled_desc', 'local_cpdlog'),
                1
            ));
            $settings->add(new admin_setting_configselect(
                'local_cpdlog/imageblogcategory',
                new lang_string('imageblogcategory', 'local_cpdlog'),
                new lang_string('imageblogcategory_desc', 'local_cpdlog'),
                'EA',
                [\local_cpdlog\local\imageblog_sync::class, 'get_category_choices']
            ));
        }
    }
    $ADMIN->add('local_cpdlog', $settings);

    // Importing CPD history from iMIS or a CSV file (decision 25).
    $importsettings = new admin_settingpage('local_cpdlog_importsettings', new lang_string('importsettings', 'local_cpdlog'));
    if ($ADMIN->fulltree) {
        $importsettings->add(new admin_setting_heading(
            'local_cpdlog/importheading',
            '',
            new lang_string('importsettings_desc', 'local_cpdlog')
        ));
        $importsettings->add(new admin_setting_configtext(
            'local_cpdlog/importiqa',
            new lang_string('importiqa', 'local_cpdlog'),
            new lang_string('importiqa_desc', 'local_cpdlog'),
            '',
            PARAM_RAW_TRIMMED
        ));
        $importsettings->add(new admin_setting_configtext(
            'local_cpdlog/importobject',
            new lang_string('importobject', 'local_cpdlog'),
            new lang_string('importobject_desc', 'local_cpdlog'),
            'CPDLogbook',
            '/^([A-Za-z][A-Za-z0-9_]{0,63})?$/'
        ));
        $importsettings->add(new admin_setting_configselect(
            'local_cpdlog/importmatch',
            new lang_string('importmatch', 'local_cpdlog'),
            new lang_string('importmatch_desc', 'local_cpdlog'),
            'imis',
            [
                'imis' => new lang_string('importmatch:imis', 'local_cpdlog'),
                'idnumber' => new lang_string('idnumber'),
                'username' => new lang_string('username'),
                'email' => new lang_string('email'),
            ]
        ));
        foreach (['member', 'key', 'date', 'title', 'provider', 'description', 'origin'] as $column) {
            $importsettings->add(new admin_setting_configtext(
                'local_cpdlog/importmap' . $column,
                new lang_string('importmap' . $column, 'local_cpdlog'),
                new lang_string('importmap' . $column . '_desc', 'local_cpdlog'),
                '',
                PARAM_RAW_TRIMMED
            ));
        }
        $importsettings->add(new admin_setting_configtextarea(
            'local_cpdlog/importmaphours',
            new lang_string('importmaphours', 'local_cpdlog'),
            new lang_string('importmaphours_desc', 'local_cpdlog'),
            '',
            PARAM_RAW
        ));
        $importsettings->add(new admin_setting_configcheckbox(
            'local_cpdlog/importnightly',
            new lang_string('importnightly', 'local_cpdlog'),
            new lang_string('importnightly_desc', 'local_cpdlog'),
            0
        ));
        $importsettings->add(new admin_setting_configcheckbox(
            'local_cpdlog/importdryrun',
            new lang_string('importdryrun', 'local_cpdlog'),
            new lang_string('importdryrun_desc', 'local_cpdlog'),
            1
        ));
    }
    $ADMIN->add('local_cpdlog', $importsettings);

    // Sending approved CPD to iMIS (decision 26).
    $pushsettings = new admin_settingpage('local_cpdlog_pushsettings', new lang_string('pushsettings', 'local_cpdlog'));
    if ($ADMIN->fulltree) {
        $payload = \local_cpdlog\local\push\payload::class;
        $pushsettings->add(new admin_setting_heading(
            'local_cpdlog/pushheading',
            '',
            new lang_string('pushsettings_desc', 'local_cpdlog')
        ));
        $pushsettings->add(new admin_setting_configcheckbox(
            'local_cpdlog/pushenabled',
            new lang_string('pushenabled', 'local_cpdlog'),
            new lang_string('pushenabled_desc', 'local_cpdlog'),
            0
        ));
        $pushsettings->add(new admin_setting_configcheckbox(
            'local_cpdlog/pushdryrun',
            new lang_string('pushdryrun', 'local_cpdlog'),
            new lang_string('pushdryrun_desc', 'local_cpdlog'),
            1
        ));
        $pushsettings->add(new admin_setting_configselect(
            'local_cpdlog/pushtarget',
            new lang_string('pushtarget', 'local_cpdlog'),
            new lang_string('pushtarget_desc', 'local_cpdlog'),
            $payload::TARGET_OBJECT,
            [
                $payload::TARGET_OBJECT => new lang_string('pushtarget:object', 'local_cpdlog'),
                $payload::TARGET_ACTIVITY => new lang_string('pushtarget:activity', 'local_cpdlog'),
            ]
        ));
        $pushsettings->add(new admin_setting_configtext(
            'local_cpdlog/pushobject',
            new lang_string('pushobject', 'local_cpdlog'),
            new lang_string('pushobject_desc', 'local_cpdlog'),
            $payload::DEFAULT_OBJECT,
            '/^[A-Za-z][A-Za-z0-9_]{0,63}$/'
        ));
        foreach ($payload::DEFAULT_FIELDS as $name => $default) {
            $pushsettings->add(new admin_setting_configtext(
                'local_cpdlog/pushmap' . $name,
                new lang_string('pushmap' . $name, 'local_cpdlog'),
                new lang_string('pushmap' . $name . '_desc', 'local_cpdlog'),
                $default,
                PARAM_RAW_TRIMMED
            ));
        }
        $pushsettings->add(new admin_setting_configtextarea(
            'local_cpdlog/pushmaphours',
            new lang_string('pushmaphours', 'local_cpdlog'),
            new lang_string('pushmaphours_desc', 'local_cpdlog'),
            $payload::DEFAULT_HOURS,
            PARAM_RAW
        ));
        $pushsettings->add(new admin_setting_configtextarea(
            'local_cpdlog/pushextra',
            new lang_string('pushextra', 'local_cpdlog'),
            new lang_string('pushextra_desc', 'local_cpdlog'),
            $payload::DEFAULT_EXTRA,
            PARAM_RAW
        ));
        $pushsettings->add(new admin_setting_configtext(
            'local_cpdlog/pushorigin',
            new lang_string('pushorigin', 'local_cpdlog'),
            new lang_string('pushorigin_desc', 'local_cpdlog'),
            $payload::DEFAULT_ORIGIN,
            PARAM_ALPHANUMEXT
        ));
        $pushsettings->add(new admin_setting_configtext(
            'local_cpdlog/pushactivitytype',
            new lang_string('pushactivitytype', 'local_cpdlog'),
            new lang_string('pushactivitytype_desc', 'local_cpdlog'),
            $payload::DEFAULT_ACTIVITY_TYPE,
            '/^[A-Za-z0-9_]{1,10}$/'
        ));
    }
    $ADMIN->add('local_cpdlog', $pushsettings);
}

// Management pages are visible to holders of local/cpdlog:manageperiods, not only site administrators.
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_categories',
    new lang_string('categories', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/categories.php'),
    'local/cpdlog:manageperiods'
));
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_periods',
    new lang_string('periods', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/periods.php'),
    'local/cpdlog:manageperiods'
));
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_snapshots',
    new lang_string('snapshots', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/snapshots.php'),
    'local/cpdlog:manageperiods'
));
// The approval queue is visible to holders of local/cpdlog:approve.
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_review',
    new lang_string('approvalqueue', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/review.php'),
    'local/cpdlog:approve'
));
// The courses that award CPD on completion are visible to staff who can view every logbook.
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_courses',
    new lang_string('cpdcourses', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/courses.php'),
    'local/cpdlog:viewall'
));
// Deleting a member's CPD data is visible to holders of local/cpdlog:deletedata.
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_deletedata',
    new lang_string('deletedata', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/deletedata.php'),
    'local/cpdlog:deletedata'
));
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_import',
    new lang_string('import', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/import.php'),
    'local/cpdlog:sync'
));
$ADMIN->add('local_cpdlog', new admin_externalpage(
    'local_cpdlog_push',
    new lang_string('push', 'local_cpdlog'),
    new moodle_url('/local/cpdlog/admin/push.php'),
    'local/cpdlog:sync'
));
