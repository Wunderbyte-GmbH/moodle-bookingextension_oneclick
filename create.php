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
 * Create an own instance: name, sample, terms.
 *
 * Entry point of the Business plan (button on the pricing page). A visitor who
 * is not signed in is sent to the login page, where an account can be created,
 * and comes back here afterwards.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use bookingextension_oneclick\form\create_instance_form;
use bookingextension_oneclick\local\instance_creator;
use bookingextension_oneclick\local\settings_helper;

require_once(__DIR__ . '/../../../../config.php');

$sitename = optional_param('sitename', '', PARAM_TEXT);
$templateid = optional_param('templateid', '', PARAM_ALPHANUMEXT);

$url = settings_helper::get_create_url();
$context = context_system::instance();

// With the name and the sample in the address, so they survive the way through the login page.
$PAGE->set_url(settings_helper::get_create_url($sitename, $templateid));
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('create_heading', 'bookingextension_oneclick'));
$PAGE->set_heading(get_string('create_heading', 'bookingextension_oneclick'));

// No guest access: the instance belongs to an account with a verified email address.
require_login(null, false);
if (isguestuser()) {
    $SESSION->wantsurl = settings_helper::get_create_url($sitename, $templateid)->out(false);
    redirect(get_login_url());
}
require_capability('bookingextension/oneclick:createinstance', $context);

$blocker = '';
if (!settings_helper::is_enabled() || !settings_helper::is_configured()) {
    $blocker = get_string('err_not_configured', 'bookingextension_oneclick');
} else if (strpos((string)$USER->username, 'guest_') === 0) {
    // Temporary account of a guest checkout: it has no real email address yet.
    $blocker = get_string('err_guest_must_register', 'bookingextension_oneclick', settings_helper::get_register_url());
} else if (empty($USER->confirmed) || strpos((string)$USER->email, '@') === false) {
    $blocker = get_string('err_email_not_verified', 'bookingextension_oneclick');
}

if ($blocker !== '') {
    echo $OUTPUT->header();
    echo $OUTPUT->notification($blocker, \core\output\notification::NOTIFY_ERROR, false);
    echo $OUTPUT->footer();
    exit;
}

$templates = settings_helper::get_templates();
$form = new create_instance_form($url->out(false), ['templates' => $templates]);
$form->set_data([
    'sitename' => $sitename,
    'templateid' => array_key_exists($templateid, $templates) ? $templateid : settings_helper::get_default_template_id(),
]);

$error = '';
if ($data = $form->get_data()) {
    $result = (new instance_creator())->create(
        (int)$USER->id,
        (string)$data->sitename,
        (string)$data->templateid,
        settings_helper::get_terms_version()
    );
    if ($result['ok']) {
        redirect(new moodle_url('/mod/booking/bookingextension/oneclick/instance.php', ['jobid' => $result['jobid']]));
    }
    $error = instance_creator::error_message($result);
}

$PAGE->requires->js_call_amd('bookingextension_oneclick/create_form', 'init');

echo $OUTPUT->header();
echo html_writer::tag(
    'p',
    get_string('create_intro', 'bookingextension_oneclick', settings_helper::get_trial_days()),
    ['class' => 'lead']
);
if ($error !== '') {
    echo $OUTPUT->notification($error, \core\output\notification::NOTIFY_ERROR, false);
}
$form->display();
echo $OUTPUT->footer();
