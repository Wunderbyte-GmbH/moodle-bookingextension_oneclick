<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * The instances of the signed-in user: state, link, delete and restore.
 *
 * With all=1 and the capability bookingextension/oneclick:viewalljobs it lists the
 * instances of all users for support.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use bookingextension_oneclick\local\instance_overview;
use bookingextension_oneclick\local\settings_helper;
use core\output\notification;

require_once(__DIR__ . '/../../../../config.php');

$all = optional_param('all', 0, PARAM_BOOL);
$action = optional_param('action', '', PARAM_ALPHA);
$jobid = optional_param('jobid', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

$context = context_system::instance();
$url = settings_helper::get_instances_url($all ? ['all' => 1] : []);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');

require_login(null, false);
if (isguestuser()) {
    $SESSION->wantsurl = $url->out(false);
    redirect(get_login_url());
}
require_capability('bookingextension/oneclick:createinstance', $context);
$canviewall = has_capability('bookingextension/oneclick:viewalljobs', $context);
if ($all) {
    require_capability('bookingextension/oneclick:viewalljobs', $context);
}

$heading = get_string($all ? 'instances_heading_all' : 'instances_heading', 'bookingextension_oneclick');
$PAGE->set_title($heading);
$PAGE->set_heading($heading);

if (!settings_helper::is_enabled() || !settings_helper::is_configured()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('err_not_configured', 'bookingextension_oneclick'), notification::NOTIFY_ERROR, false);
    echo $OUTPUT->footer();
    exit;
}

$overview = new instance_overview();
$ownurl = settings_helper::get_instances_url();

// Actions work on the own instances only: the provisioner checks the owner again.
if (!$all && $jobid > 0 && in_array($action, ['delete', 'restore'], true)) {
    $instance = $overview->get_for_user((int)$USER->id, $jobid);
    $allowed = $instance !== null && ($action === 'delete' ? $instance['candelete'] : $instance['canrestore']);
    if (!$allowed) {
        redirect(
            $ownurl,
            get_string('instances_action_not_possible', 'bookingextension_oneclick'),
            null,
            notification::NOTIFY_ERROR
        );
    }

    if ($action === 'delete' && !$confirm) {
        $PAGE->set_url(settings_helper::get_instances_url(['action' => 'delete', 'jobid' => $jobid]));
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('instances_delete_confirm', 'bookingextension_oneclick', (object)[
                'name' => s($instance['name']),
                'host' => s($instance['host']),
                'days' => settings_helper::DELETE_GRACE_DAYS,
            ]),
            new single_button(
                settings_helper::get_instances_url(['action' => 'delete', 'jobid' => $jobid, 'confirm' => 1]),
                get_string('instances_delete', 'bookingextension_oneclick'),
                'post',
                single_button::BUTTON_DANGER
            ),
            $ownurl
        );
        echo $OUTPUT->footer();
        exit;
    }

    require_sesskey();
    $result = $action === 'delete'
        ? $overview->delete((int)$USER->id, $jobid)
        : $overview->restore((int)$USER->id, $jobid);
    redirect($ownurl, $result['message'], null, $result['ok'] ? notification::NOTIFY_SUCCESS : notification::NOTIFY_ERROR);
}

$data = $all ? $overview->for_all((int)$USER->id) : $overview->for_user((int)$USER->id);

$dateformat = get_string('strftimedate', 'langconfig');
$prepare = function (array $instance) use ($all, $dateformat): array {
    $instance['name'] = format_string($instance['name']);
    $instance['createdtext'] = $instance['created'] > 0 ? userdate($instance['created'], $dateformat) : '';
    $instance['paymentlabel'] = get_string(
        $instance['paid'] ? 'instances_payment_paid' : 'instances_payment_unpaid',
        'bookingextension_oneclick'
    );
    if (!$all) {
        $instance['progressurl'] = (new moodle_url(
            '/mod/booking/bookingextension/oneclick/instance.php',
            ['jobid' => $instance['jobid']]
        ))->out(false);
        $instance['deleteurl'] = settings_helper::get_instances_url(
            ['action' => 'delete', 'jobid' => $instance['jobid']]
        )->out(false);
        $instance['restoreurl'] = settings_helper::get_instances_url(
            ['action' => 'restore', 'jobid' => $instance['jobid']]
        )->out(false);
    }
    return $instance;
};

$current = array_map($prepare, $data['current']);
$ended = array_map($prepare, $data['ended']);

echo $OUTPUT->header();
if (!$data['ok']) {
    echo $OUTPUT->notification($data['error'], notification::NOTIFY_ERROR, false);
}
echo $OUTPUT->render_from_template('bookingextension_oneclick/instances_page', [
    'all' => (bool)$all,
    'loaded' => $data['ok'],
    'current' => $current,
    'hascurrent' => !empty($current),
    'ended' => $ended,
    'hasended' => !empty($ended),
    'createurl' => settings_helper::get_create_url()->out(false),
    'sesskey' => sesskey(),
    'allurl' => (!$all && $canviewall) ? settings_helper::get_instances_url(['all' => 1])->out(false) : '',
    'ownurl' => $all ? $ownurl->out(false) : '',
]);
echo $OUTPUT->footer();
