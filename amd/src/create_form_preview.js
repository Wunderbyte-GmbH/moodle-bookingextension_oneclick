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
 * Side-preview creation form: name, sample and acceptance of the terms.
 *
 * When terms have to be accepted, the assistant does not create the site from the
 * chat. It opens this form beside the chat instead: the same form as on the form
 * page, loaded as a dynamic form. After a successful submission the panel switches
 * to the progress display of the new site.
 *
 * @module     bookingextension_oneclick/create_form_preview
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import DynamicForm from 'core_form/dynamicform';
import {init as initNameCheck} from 'bookingextension_oneclick/create_form';
import {render as renderSpawnPreview} from 'bookingextension_oneclick/spawn_preview';

/** The shared side-preview container the engine injects our HTML into. */
const PREVIEW_CONTAINER_ID = 'booking-ai-side-preview';

/** PHP class of the dynamic form. */
const FORM_CLASS = 'bookingextension_oneclick\\form\\create_instance_dynamic_form';

/** Seconds the progress display counts down when the server names no other value. */
const DEFAULT_ETA = 120;

/**
 * Escape a string for safe insertion into HTML.
 *
 * @param {string} value
 * @return {string}
 */
const escapeHtml = (value) => String(value === null || value === undefined ? '' : value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

/**
 * Frame of the panel; the form itself is loaded into it.
 *
 * @param {object} strings {heading, intro, loading, fallback}
 * @param {string} createurl Address of the form page, as a way out when the form cannot load.
 * @return {string}
 */
const buildMarkup = (strings, createurl) => '<div class="oneclick-create-form card border-0" '
    + 'data-region="oneclick-create">'
    + '<div class="card-body p-4">'
    + '<h5 class="mb-2">' + escapeHtml(strings.heading) + '</h5>'
    + '<p class="text-muted mb-3">' + escapeHtml(strings.intro) + '</p>'
    + '<div class="alert alert-danger d-none" data-region="oneclick-create-error" role="alert"></div>'
    + '<div data-region="oneclick-create-formhost">'
    + '<p class="text-muted small">' + escapeHtml(strings.loading) + '</p>'
    + '</div>'
    + (createurl
        ? '<p class="small mt-3 mb-0"><a href="' + escapeHtml(createurl) + '">' + escapeHtml(strings.fallback) + '</a></p>'
        : '')
    + '</div></div>';

/**
 * Load the form and react to its submission, once the engine has injected the markup.
 *
 * @param {object} payload {sitename, templateid, eta}
 * @param {number} contextid
 * @return {void}
 */
const wireForm = (payload, contextid) => {
    const container = document.getElementById(PREVIEW_CONTAINER_ID);
    const card = container ? container.querySelector('[data-region="oneclick-create"]') : null;
    if (!card) {
        return;
    }
    const host = card.querySelector('[data-region="oneclick-create-formhost"]');
    const errorBox = card.querySelector('[data-region="oneclick-create-error"]');
    if (!host) {
        return;
    }

    const showError = (message) => {
        if (errorBox && message) {
            errorBox.textContent = message;
            errorBox.classList.remove('d-none');
        }
    };

    const formArgs = {sitename: payload.sitename, templateid: payload.templateid};
    const form = new DynamicForm(host, FORM_CLASS);

    // The name check listens on the name field, which is replaced whenever the form is rendered again.
    const loadForm = (args) => form.load(args).then(() => initNameCheck()).catch((error) => {
        showError(error && error.message ? error.message : '');
    });

    form.addEventListener(form.events.SERVER_VALIDATION_ERROR, () => {
        window.setTimeout(initNameCheck, 0);
    });

    form.addEventListener(form.events.FORM_SUBMITTED, (event) => {
        event.preventDefault();
        const result = event.detail || {};
        if (!result.ok) {
            // The request was refused (e.g. a trial is already running): show why and offer the form again.
            showError(result.message);
            loadForm(formArgs);
            return;
        }
        renderSpawnPreview({
            jobid: result.jobid,
            host: result.host,
            review: result.review,
            eta: payload.eta || DEFAULT_ETA,
        }, contextid).then((html) => {
            card.outerHTML = html;
            return html;
        }).catch(() => {
            // The site is requested even when the progress display cannot be drawn.
            card.remove();
        });
    });

    loadForm(formArgs);
};

/**
 * Render the preview. Called by the agent's dispatchSkillPreview for our js_module.
 *
 * The engine injects the returned HTML into the side preview, so the form is loaded
 * on the next tick, once that injection has happened.
 *
 * @param {object} payload {sitename, templateid, createurl, eta, strings}
 * @param {number} contextid
 * @return {Promise<string>} HTML to inject.
 */
export const render = async(payload, contextid) => {
    const safePayload = {
        sitename: (payload && payload.sitename) || '',
        templateid: (payload && payload.templateid) || '',
        createurl: (payload && payload.createurl) || '',
        eta: parseInt(payload && payload.eta, 10) || DEFAULT_ETA,
    };
    // All texts come server-rendered in the language of the conversation.
    const given = (payload && typeof payload.strings === 'object' && payload.strings) || {};
    const strings = {
        heading: given.heading || 'Create your own site',
        intro: given.intro || '',
        loading: given.loading || '…',
        fallback: given.fallback || 'Open the form on its own page',
    };

    window.setTimeout(() => wireForm(safePayload, contextid), 0);

    return buildMarkup(strings, safePayload.createurl);
};
