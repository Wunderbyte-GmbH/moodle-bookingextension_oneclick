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
 * Progress of an own instance while it is created.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use bookingextension_oneclick\local\job_repository;
use bookingextension_oneclick\local\settings_helper;

require_once(__DIR__ . '/../../../../config.php');

$jobid = required_param('jobid', PARAM_INT);

$context = context_system::instance();
$PAGE->set_url(new moodle_url('/mod/booking/bookingextension/oneclick/instance.php', ['jobid' => $jobid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('instance_heading', 'bookingextension_oneclick'));
$PAGE->set_heading(get_string('instance_heading', 'bookingextension_oneclick'));

require_login(null, false);
require_capability('bookingextension/oneclick:createinstance', $context);

// A user sees only their own instances.
$job = job_repository::get_owned($jobid, (int)$USER->id);
if ($job === null) {
    throw new moodle_exception('error_job_not_found', 'bookingextension_oneclick');
}

$payload = [
    'jobid' => (int)$job->jobid,
    'host' => (string)$job->targethost,
    'review' => $job->reviewstatus === 'pending',
    'eta' => 120,
];
$PAGE->requires->js_call_amd('bookingextension_oneclick/instance_page', 'init', [$payload, $context->id]);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('bookingextension_oneclick/instance_page', [
    'host' => (string)$job->targethost,
    'sitename' => format_string((string)$job->sitename),
    'listurl' => settings_helper::get_instances_url()->out(false),
]);
echo $OUTPUT->footer();
