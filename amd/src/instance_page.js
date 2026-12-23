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
 * Progress of an instance on its own page (instance.php).
 *
 * Shows the same live status block as the side preview of the AI assistant.
 *
 * @module     bookingextension_oneclick/instance_page
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {render} from 'bookingextension_oneclick/spawn_preview';

/**
 * Fill the status block and start the status poll.
 *
 * @param {object} payload {jobid, host, review, eta}
 * @param {number} contextid
 * @return {Promise<void>}
 */
export const init = async(payload, contextid) => {
    const container = document.querySelector('[data-region="oneclick-instance-status"]');
    if (!container) {
        return;
    }
    container.innerHTML = await render(payload, contextid);
};
