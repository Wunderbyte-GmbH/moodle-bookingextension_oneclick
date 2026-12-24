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
 * Form to create an own instance.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_oneclick\form;

use bookingextension_oneclick\local\instance_creator;
use bookingextension_oneclick\local\settings_helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Name of the site, choice of a sample and acceptance of the terms.
 *
 * Custom data: 'templates' (id => description), 'creator' (instance_creator, optional).
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class create_instance_form extends \moodleform {
    /** Longest name accepted; the address label derived from it is cut at 63 characters. */
    public const MAX_NAME_LENGTH = 60;

    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition() {
        self::add_elements($this->_form, (array)($this->_customdata['templates'] ?? []));
        $this->add_action_buttons(false, get_string('create_submit', 'bookingextension_oneclick'));
    }

    /**
     * Add the fields of the form: name, sample and, where terms are in force, the checkbox.
     *
     * Shared with the form in the side panel of the assistant ({@see create_instance_dynamic_form}).
     *
     * @param \MoodleQuickForm $mform
     * @param array $templates id => description
     * @return void
     */
    public static function add_elements(\MoodleQuickForm $mform, array $templates): void {

        $mform->addElement('text', 'sitename', get_string('create_sitename', 'bookingextension_oneclick'), [
            'maxlength' => self::MAX_NAME_LENGTH,
            'size' => 40,
            'data-region' => 'oneclick-sitename',
        ]);
        $mform->setType('sitename', PARAM_TEXT);
        $mform->addRule('sitename', get_string('err_sitename_required', 'bookingextension_oneclick'), 'required', null, 'client');
        $mform->addElement(
            'static',
            'sitenamehint',
            '',
            \html_writer::div(
                get_string('create_sitename_hint', 'bookingextension_oneclick', settings_helper::get_host_suffix()),
                'small',
                ['data-region' => 'oneclick-namecheck', 'aria-live' => 'polite']
            )
        );

        if (count($templates) > 1) {
            $radios = [];
            foreach ($templates as $id => $description) {
                $label = trim((string)$description) !== '' ? format_string((string)$description) : s((string)$id);
                $radios[] = $mform->createElement('radio', 'templateid', '', $label, (string)$id);
            }
            $mform->addGroup($radios, 'templategroup', get_string('create_template', 'bookingextension_oneclick'), ['<br>'], false);
        } else {
            $mform->addElement('hidden', 'templateid');
        }
        $mform->setType('templateid', PARAM_ALPHANUMEXT);
        $mform->setDefault('templateid', settings_helper::get_default_template_id());

        if (settings_helper::terms_required()) {
            $mform->addElement('checkbox', 'acceptterms', '', self::terms_label());
            $mform->addRule(
                'acceptterms',
                get_string('create_terms_required', 'bookingextension_oneclick'),
                'required',
                null,
                'client'
            );
        }
    }

    /**
     * Label of the checkbox, with links to the two texts where their addresses are set.
     *
     * @return string HTML
     */
    private static function terms_label(): string {
        $link = function (string $url, string $text): string {
            return $url === '' ? $text : \html_writer::link($url, $text, ['target' => '_blank', 'rel' => 'noopener']);
        };

        return get_string('create_terms_label', 'bookingextension_oneclick', (object)[
            'terms' => $link(settings_helper::get_terms_url(), get_string('create_terms_name', 'bookingextension_oneclick')),
            'dpa' => $link(settings_helper::get_dpa_url(), get_string('create_dpa_name', 'bookingextension_oneclick')),
        ]);
    }

    /**
     * Server-side validation: name, sample and terms. The name is checked with the
     * provisioner, so a taken or reserved name is refused before any request.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        return $errors + self::validate_fields(
            (array)$data,
            (array)($this->_customdata['templates'] ?? []),
            $this->_customdata['creator'] ?? null
        );
    }

    /**
     * Check name, sample and terms. Shared with {@see create_instance_dynamic_form}.
     *
     * @param array $data Submitted values.
     * @param array $templates id => description
     * @param instance_creator|null $creator Used for the name check; a new one when null.
     * @return array field => message
     */
    public static function validate_fields(array $data, array $templates, ?instance_creator $creator = null): array {
        $errors = [];

        $templateid = (string)($data['templateid'] ?? '');
        if ($templateid === '' || !array_key_exists($templateid, $templates)) {
            $field = count($templates) > 1 ? 'templategroup' : 'sitename';
            $errors[$field] = get_string('err_template_invalid', 'bookingextension_oneclick');
        }

        if (settings_helper::terms_required() && empty($data['acceptterms'])) {
            $errors['acceptterms'] = get_string('create_terms_required', 'bookingextension_oneclick');
        }

        $sitename = trim((string)($data['sitename'] ?? ''));
        if ($sitename === '') {
            $errors['sitename'] = get_string('err_sitename_required', 'bookingextension_oneclick');
        } else if (empty($errors['sitename'])) {
            $creator = $creator ?? new instance_creator();
            $check = $creator->check_name($sitename);
            if (!$check['available']) {
                $errors['sitename'] = $check['message'];
            }
        }

        return $errors;
    }
}
