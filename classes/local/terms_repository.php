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
 * Stored acceptances of the Business terms and the data processing agreement.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace bookingextension_oneclick\local;

/**
 * Persistence helper for the acceptance of the terms, one row per instance and version.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class terms_repository {
    /** Database table name. */
    public const TABLE = 'bookingextension_oneclick_terms';

    /**
     * Store that a user accepted a version of the terms for an instance.
     *
     * @param int $userid User who ticked the checkbox.
     * @param int $jobid Provisioner job id of the instance.
     * @param string $termsversion Version of the texts that was shown.
     * @return int Local record id.
     */
    public static function record(int $userid, int $jobid, string $termsversion): int {
        global $DB;

        return (int)$DB->insert_record(self::TABLE, (object)[
            'userid' => $userid,
            'jobid' => $jobid,
            'termsversion' => $termsversion,
            'timeaccepted' => time(),
        ]);
    }

    /**
     * The newest acceptance stored for an instance, or null.
     *
     * @param int $jobid Provisioner job id.
     * @return \stdClass|null
     */
    public static function get_latest_for_job(int $jobid): ?\stdClass {
        global $DB;

        $records = $DB->get_records(self::TABLE, ['jobid' => $jobid], 'timeaccepted DESC, id DESC', '*', 0, 1);
        return empty($records) ? null : reset($records);
    }

    /**
     * Delete all acceptances of a user (privacy).
     *
     * @param int $userid
     * @return void
     */
    public static function delete_for_user(int $userid): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['userid' => $userid]);
    }
}
