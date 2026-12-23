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
 * Web service: availability of a site name.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_oneclick\external;

use bookingextension_oneclick\local\instance_creator;
use bookingextension_oneclick\local\settings_helper;
use context_system;
use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');

/**
 * Tells the creation form while the user types whether the name is free.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_site_name extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sitename' => new external_value(PARAM_TEXT, 'Name of the site as typed'),
        ]);
    }

    /**
     * Check the name with the provisioner.
     *
     * @param string $sitename
     * @return array
     */
    public static function execute(string $sitename): array {
        $params = self::validate_parameters(self::execute_parameters(), ['sitename' => $sitename]);

        $context = context_system::instance();
        self::validate_context($context);
        require_capability('bookingextension/oneclick:createinstance', $context);

        if (!settings_helper::is_enabled() || !settings_helper::is_configured()) {
            throw new \moodle_exception('err_not_configured', 'bookingextension_oneclick');
        }

        $check = (new instance_creator())->check_name((string)$params['sitename']);

        return [
            'available' => $check['available'],
            'reason' => $check['reason'],
            'host' => $check['host'],
            'message' => $check['message'],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'available' => new external_value(PARAM_BOOL, 'Whether the name can be used'),
            'reason' => new external_value(PARAM_ALPHA, 'available, taken, reserved, invalid or unknown'),
            'host' => new external_value(PARAM_RAW, 'Address the instance would get', VALUE_DEFAULT, ''),
            'message' => new external_value(PARAM_RAW, 'Message for the user'),
        ]);
    }
}
