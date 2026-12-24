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
 * The creation form as a dynamic form, shown in the side panel of the assistant.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_oneclick\form;

use bookingextension_oneclick\local\instance_creator;
use bookingextension_oneclick\local\settings_helper;
use context;
use context_system;
use core_form\dynamic_form;
use moodle_exception;
use moodle_url;

/**
 * Same fields and checks as {@see create_instance_form}, submitted without leaving the page.
 *
 * The assistant opens it beside the chat when terms have to be accepted: the user
 * ticks the checkbox themselves, so the acceptance is as clear as on the form page.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class create_instance_dynamic_form extends dynamic_form {
    /** @var instance_creator|null Replaces the creator in tests. */
    public static ?instance_creator $testcreator = null;

    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition() {
        create_instance_form::add_elements($this->_form, settings_helper::get_templates());
        $this->add_action_buttons(false, get_string('create_submit', 'bookingextension_oneclick'));
    }

    /**
     * Server-side validation, the same as on the form page.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        return $errors + create_instance_form::validate_fields(
            (array)$data,
            settings_helper::get_templates(),
            self::$testcreator
        );
    }

    /**
     * Context of the form.
     *
     * @return context
     */
    protected function get_context_for_dynamic_submission(): context {
        return context_system::instance();
    }

    /**
     * Only an account with a verified email address and the capability may create a site.
     *
     * @return void
     */
    protected function check_access_for_dynamic_submission(): void {
        global $USER;

        require_capability('bookingextension/oneclick:createinstance', $this->get_context_for_dynamic_submission());

        if (!settings_helper::is_enabled() || !settings_helper::is_configured()) {
            throw new moodle_exception('err_not_configured', 'bookingextension_oneclick');
        }
        if (isguestuser() || strpos((string)$USER->username, 'guest_') === 0) {
            throw new moodle_exception(
                'err_guest_must_register',
                'bookingextension_oneclick',
                '',
                settings_helper::get_register_url()
            );
        }
        if (empty($USER->confirmed) || strpos((string)$USER->email, '@') === false) {
            throw new moodle_exception('err_email_not_verified', 'bookingextension_oneclick');
        }
    }

    /**
     * Request the site. The answer feeds the progress display of the side panel.
     *
     * @return array{ok:bool,message:string,jobid:int,host:string,review:bool}
     */
    public function process_dynamic_submission() {
        global $USER;

        $data = $this->get_data();
        $creator = self::$testcreator ?? new instance_creator();
        $result = $creator->create(
            (int)$USER->id,
            (string)$data->sitename,
            (string)$data->templateid,
            settings_helper::get_terms_version()
        );

        if (empty($result['ok'])) {
            return [
                'ok' => false,
                'message' => instance_creator::error_message($result),
                'jobid' => 0,
                'host' => '',
                'review' => false,
            ];
        }

        return [
            'ok' => true,
            'message' => '',
            'jobid' => (int)$result['jobid'],
            'host' => (string)$result['host'],
            'review' => !empty($result['review']),
        ];
    }

    /**
     * Name and sample the assistant already knows.
     *
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        $templates = settings_helper::get_templates();
        $templateid = $this->optional_param('templateid', '', PARAM_ALPHANUMEXT);
        $this->set_data([
            'sitename' => $this->optional_param('sitename', '', PARAM_TEXT),
            'templateid' => array_key_exists($templateid, $templates) ? $templateid : settings_helper::get_default_template_id(),
        ]);
    }

    /**
     * Page the form belongs to when it is not shown in the side panel.
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url {
        return settings_helper::get_create_url();
    }
}
