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
 * Availability of the site name while the user types (create.php).
 *
 * The form checks the name again on the server when it is sent; this is only
 * the early answer.
 *
 * @module     bookingextension_oneclick/create_form
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/** Wait this long after the last key before asking. */
const DEBOUNCE_MS = 450;

/**
 * Wire the name field to the availability check.
 *
 * @return {void}
 */
export const init = () => {
    const input = document.querySelector('[data-region="oneclick-sitename"]');
    const output = document.querySelector('[data-region="oneclick-namecheck"]');
    if (!input || !output) {
        return;
    }

    const hint = output.textContent;
    let timer = null;
    let latest = 0;

    const show = (text, state) => {
        output.textContent = text;
        output.classList.toggle('text-success', state === 'ok');
        output.classList.toggle('text-danger', state === 'error');
    };

    const check = () => {
        const name = input.value.trim();
        if (name === '') {
            show(hint, '');
            return;
        }
        const request = ++latest;
        Ajax.call([{
            methodname: 'bookingextension_oneclick_check_site_name',
            args: {sitename: name},
        }])[0].then((result) => {
            // Only the answer to the newest question counts.
            if (request === latest) {
                show(result.message, result.available ? 'ok' : (result.reason === 'unknown' ? '' : 'error'));
            }
            return result;
        }).catch(() => {
            if (request === latest) {
                show(hint, '');
            }
        });
    };

    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(check, DEBOUNCE_MS);
    });

    if (input.value.trim() !== '') {
        check();
    }
};
