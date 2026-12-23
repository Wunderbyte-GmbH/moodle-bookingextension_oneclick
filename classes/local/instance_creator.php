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
 * Creates an instance through the provisioner, for the form and for the agent skill.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace bookingextension_oneclick\local;

/**
 * The one path from "this user wants a site with this name" to a provisioner job.
 *
 * Used by the creation form (create.php) and by the agent skill
 * oneclick.create_instance, so both follow the same rules: the provisioner owns
 * the naming, the job is stored locally for the status poll, and the acceptance
 * of the terms is stored with the job.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class instance_creator {
    /** Name is free. */
    public const NAME_AVAILABLE = 'available';

    /** A live instance holds the name. */
    public const NAME_TAKEN = 'taken';

    /** The name is reserved by the platform. */
    public const NAME_RESERVED = 'reserved';

    /** The name gives no usable address. */
    public const NAME_INVALID = 'invalid';

    /** The provisioner could not be asked. */
    public const NAME_UNKNOWN = 'unknown';

    /** @var provisioner_client */
    private provisioner_client $client;

    /**
     * Constructor.
     *
     * @param provisioner_client|null $client Client to use (tests pass a fake).
     */
    public function __construct(?provisioner_client $client = null) {
        $this->client = $client ?? new provisioner_client();
    }

    /**
     * Ask the provisioner whether a site name can be used.
     *
     * @param string $sitename Name as the user typed it.
     * @return array{available:bool,reason:string,host:string,message:string}
     */
    public function check_name(string $sitename): array {
        $sitename = trim($sitename);
        if ($sitename === '') {
            return self::name_result(self::NAME_INVALID, '');
        }

        $response = $this->client->check_site_name($sitename);
        if (!$response['ok']) {
            return self::name_result(self::NAME_UNKNOWN, '');
        }

        $body = $response['body'];
        $reason = (string)($body['reason'] ?? '');
        $known = [self::NAME_AVAILABLE, self::NAME_TAKEN, self::NAME_RESERVED, self::NAME_INVALID];
        if (!in_array($reason, $known, true) || empty($body['available']) !== ($reason !== self::NAME_AVAILABLE)) {
            return self::name_result(self::NAME_UNKNOWN, '');
        }

        return self::name_result($reason, trim((string)($body['target_host'] ?? '')));
    }

    /**
     * Build the result of a name check with its message for the user.
     *
     * @param string $reason One of the NAME_* constants.
     * @param string $host Address the instance would get (empty if none).
     * @return array{available:bool,reason:string,host:string,message:string}
     */
    private static function name_result(string $reason, string $host): array {
        return [
            'available' => $reason === self::NAME_AVAILABLE,
            'reason' => $reason,
            'host' => $host,
            'message' => get_string('name_' . $reason, 'bookingextension_oneclick', $host),
        ];
    }

    /**
     * Request the instance and start the provisioning.
     *
     * The caller has checked the rights of the user, the template and, where
     * terms are required, the checkbox. An empty $termsversion stores no acceptance.
     *
     * @param int $userid Owner of the new instance.
     * @param string $sitename Name as the user typed it.
     * @param string $templateid Provisioner template id.
     * @param string $termsversion Version of the terms the user accepted, or ''.
     * @return array Keys: ok (bool); on success jobid, host, release, status, reviewstatus,
     *               review (bool), executestarted (bool); on failure phase, httpcode, response.
     */
    public function create(int $userid, string $sitename, string $templateid, string $termsversion = ''): array {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid], 'id, email, confirmed', MUST_EXIST);

        // The provisioner derives release, namespace and host from the name.
        $spawn = $this->client->spawn([
            'requester_user_id' => (int)$userid,
            'requester_email' => \core_text::strtolower(trim((string)$user->email)),
            'requester_email_verified' => !empty($user->confirmed),
            'request_ip' => (string)getremoteaddr(),
            'template_id' => $templateid,
            'site_name' => trim($sitename),
            'trial_days' => settings_helper::get_trial_days(),
        ]);

        if (!$spawn['ok']) {
            return [
                'ok' => false,
                'phase' => 'spawn',
                'httpcode' => (int)($spawn['httpcode'] ?? 0),
                'response' => $spawn,
            ];
        }

        $body = $spawn['body'];
        $jobid = (int)($body['job_id'] ?? 0);
        if ($jobid <= 0) {
            return ['ok' => false, 'phase' => 'spawn', 'httpcode' => (int)($spawn['httpcode'] ?? 0), 'response' => $spawn];
        }

        $reviewstatus = (string)($body['review_status'] ?? 'not_required');
        $status = (string)($body['status'] ?? 'pending');
        $host = trim((string)($body['target_host'] ?? ''));
        $release = trim((string)($body['target_release'] ?? ''));
        $namespace = trim((string)($body['target_namespace'] ?? $release));

        // Start provisioning right away unless an operator has to approve first.
        $executestarted = false;
        if ($reviewstatus === 'not_required') {
            $exec = $this->client->execute($jobid);
            if ($exec['ok']) {
                $executestarted = true;
                $status = (string)($exec['body']['status'] ?? 'running');
            }
        }

        job_repository::create([
            'userid' => $userid,
            'jobid' => $jobid,
            'sitename' => trim($sitename),
            'templateid' => $templateid,
            'targetrelease' => $release,
            'targetnamespace' => $namespace,
            'targethost' => $host,
            'status' => $status,
            'reviewstatus' => $reviewstatus,
        ]);

        if ($termsversion !== '') {
            terms_repository::record($userid, $jobid, $termsversion);
        }

        // Register the new instance as a SAML2 service provider on the local IdP, so
        // the single sign-on of the instance works. Never fails the request.
        saml2_sp_registry::register_host($host);

        return [
            'ok' => true,
            'jobid' => $jobid,
            'host' => $host,
            'release' => $release,
            'status' => $status,
            'reviewstatus' => $reviewstatus,
            'review' => $reviewstatus === 'pending',
            'executestarted' => $executestarted,
        ];
    }

    /**
     * A message in the language of the user for a refused request.
     *
     * The text of the provisioner is written for operators (it names settings of
     * the server), so the form shows its own wording per case.
     *
     * @param array $result Failed result of create().
     * @return string
     */
    public static function error_message(array $result): string {
        $detail = (string)($result['response']['detail'] ?? '');

        switch ((int)($result['httpcode'] ?? 0)) {
            case 400:
                return get_string('error_bad_request', 'bookingextension_oneclick');
            case 401:
                return get_string('error_auth', 'bookingextension_oneclick');
            case 409:
                // Either the caller already runs a trial, or the name went to somebody else meanwhile.
                if (stripos($detail, 'active trial') !== false) {
                    return get_string('error_already_active', 'bookingextension_oneclick');
                }
                return get_string('name_' . (stripos($detail, 'reserved') !== false
                    ? self::NAME_RESERVED : self::NAME_TAKEN), 'bookingextension_oneclick', '');
            case 422:
                if (stripos($detail, 'verified') !== false) {
                    return get_string('error_not_verified', 'bookingextension_oneclick');
                }
                return get_string('error_refused', 'bookingextension_oneclick');
            case 429:
                return get_string('error_rate_limited', 'bookingextension_oneclick');
            case 503:
                return get_string('error_unavailable', 'bookingextension_oneclick');
            case 0:
                return get_string('error_transport', 'bookingextension_oneclick');
            default:
                return get_string('error_generic', 'bookingextension_oneclick');
        }
    }
}
