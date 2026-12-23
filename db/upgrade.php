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
 * Upgrade steps of bookingextension_oneclick.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Run the upgrade steps.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_bookingextension_oneclick_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026122300) {
        // Acceptances of the terms, per instance and version.
        $table = new xmldb_table('bookingextension_oneclick_terms');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('jobid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('termsversion', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timeaccepted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('jobid_idx', XMLDB_INDEX_NOTUNIQUE, ['jobid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // The release is now the plain name of the site, which is free again once an
        // instance is gone for good. So it is no longer unique among the stored jobs.
        $jobs = new xmldb_table('bookingextension_oneclick_jobs');
        $unique = new xmldb_index('targetrelease_uix', XMLDB_INDEX_UNIQUE, ['targetrelease']);
        if ($dbman->index_exists($jobs, $unique)) {
            $dbman->drop_index($jobs, $unique);
        }
        $plain = new xmldb_index('targetrelease_idx', XMLDB_INDEX_NOTUNIQUE, ['targetrelease']);
        if (!$dbman->index_exists($jobs, $plain)) {
            $dbman->add_index($jobs, $plain);
        }

        upgrade_plugin_savepoint(true, 2026122300, 'bookingextension', 'oneclick');
    }

    return true;
}
