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

namespace bookingextension_oneclick\local;

/**
 * What the "My instances" page shows: the jobs of a user as instances with a state.
 *
 * The provisioner is the source of truth. This class reads its job list and turns
 * each job into one of a few states a customer understands, with the actions that
 * state allows.
 *
 * @package    bookingextension_oneclick
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class instance_overview {
    /** Waiting for a manual review. */
    public const STATE_REVIEW = 'review';

    /** Being created. */
    public const STATE_CREATING = 'creating';

    /** Online, not paid yet. */
    public const STATE_TRIAL = 'trial';

    /** Online and paid. */
    public const STATE_PAID = 'paid';

    /** Offline because the trial ended without a payment. Comes back with a payment. */
    public const STATE_OFFLINE_UNPAID = 'offlineunpaid';

    /** Offline because the owner deleted it. Can be restored. */
    public const STATE_OFFLINE_DELETED = 'offlinedeleted';

    /** Creation failed. */
    public const STATE_FAILED = 'failed';

    /** Gone for good. */
    public const STATE_DELETED = 'deleted';

    /** States of an instance that still exists. */
    public const CURRENT_STATES = [
        self::STATE_REVIEW,
        self::STATE_CREATING,
        self::STATE_TRIAL,
        self::STATE_PAID,
        self::STATE_OFFLINE_UNPAID,
        self::STATE_OFFLINE_DELETED,
    ];

    /** Ended instances shown at most. */
    public const MAX_ENDED = 10;

    /** Rows asked for the operator view. */
    public const OPERATOR_LIMIT = 500;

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
     * The instances of one user.
     *
     * @param int $userid
     * @param int|null $now Time to compare with (tests).
     * @return array{ok:bool,error:string,current:array,ended:array}
     */
    public function for_user(int $userid, ?int $now = null): array {
        return $this->build($this->client->list_jobs($userid), false, $now ?? time());
    }

    /**
     * The instances of all users, for the operator view.
     *
     * The caller checks the capability bookingextension/oneclick:viewalljobs.
     *
     * @param int $operatoruserid Acting user.
     * @param int|null $now Time to compare with (tests).
     * @return array{ok:bool,error:string,current:array,ended:array}
     */
    public function for_all(int $operatoruserid, ?int $now = null): array {
        return $this->build($this->client->list_all_jobs($operatoruserid, self::OPERATOR_LIMIT), true, $now ?? time());
    }

    /**
     * One instance of a user, or null when the user has no such job.
     *
     * @param int $userid
     * @param int $jobid Job id of the provisioner.
     * @return array|null
     */
    public function get_for_user(int $userid, int $jobid): ?array {
        $overview = $this->for_user($userid);
        foreach (array_merge($overview['current'], $overview['ended']) as $instance) {
            if ($instance['jobid'] === $jobid) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Take the own instance offline. It can be restored until the date in the answer.
     *
     * @param int $userid
     * @param int $jobid
     * @return array{ok:bool,message:string}
     */
    public function delete(int $userid, int $jobid): array {
        $result = $this->client->delete_instance($jobid, $userid);
        if (!$result['ok']) {
            return ['ok' => false, 'message' => self::error_message($result)];
        }
        $until = self::to_time($result['body']['delete_after'] ?? null);
        if ($until <= 0) {
            return ['ok' => true, 'message' => get_string('instances_deleted', 'bookingextension_oneclick')];
        }
        $date = userdate($until, get_string('strftimedate', 'langconfig'));
        return ['ok' => true, 'message' => get_string('instances_deleted_until', 'bookingextension_oneclick', $date)];
    }

    /**
     * Bring the own instance back online.
     *
     * @param int $userid
     * @param int $jobid
     * @return array{ok:bool,message:string}
     */
    public function restore(int $userid, int $jobid): array {
        $result = $this->client->restore_instance($jobid, $userid);
        if (!$result['ok']) {
            return ['ok' => false, 'message' => self::error_message($result)];
        }
        return ['ok' => true, 'message' => get_string('instances_restored', 'bookingextension_oneclick')];
    }

    /**
     * Turn the job list of the provisioner into instances.
     *
     * @param array $result Client result of list_jobs() or list_all_jobs().
     * @param bool $withowner Keep the owner of each job (operator view).
     * @param int $now
     * @return array{ok:bool,error:string,current:array,ended:array}
     */
    private function build(array $result, bool $withowner, int $now): array {
        if (!$result['ok']) {
            return ['ok' => false, 'error' => self::error_message($result), 'current' => [], 'ended' => []];
        }
        $body = $result['body'];
        $jobs = (isset($body['jobs']) && is_array($body['jobs'])) ? $body['jobs'] : (array_is_list($body) ? $body : []);

        $current = [];
        $ended = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || (int)($job['job_id'] ?? 0) <= 0) {
                continue;
            }
            $instance = self::describe($job, $now);
            if ($withowner) {
                $instance['owneremail'] = trim((string)($job['requester_email'] ?? ''));
                $instance['owneruserid'] = (int)($job['requester_user_id'] ?? 0);
                $instance['errorsummary'] = trim((string)($job['error_summary'] ?? ''));
            }
            if (in_array($instance['state'], self::CURRENT_STATES, true)) {
                $current[] = $instance;
            } else if ($withowner || count($ended) < self::MAX_ENDED) {
                $ended[] = $instance;
            }
        }
        return ['ok' => true, 'error' => '', 'current' => $current, 'ended' => $ended];
    }

    /**
     * State, texts and allowed actions of one job.
     *
     * @param array $job One item of GET /jobs.
     * @param int $now
     * @return array
     */
    public static function describe(array $job, int $now): array {
        $status = (string)($job['status'] ?? '');
        $deletionstate = (string)($job['deletion_state'] ?? '');
        $paid = (string)($job['payment_status'] ?? '') === 'paid';
        $host = trim((string)($job['target_host'] ?? ''));
        $trialends = self::to_time($job['trial_ends_at'] ?? null);
        $deleteafter = self::to_time($job['delete_after'] ?? null);
        $dateformat = get_string('strftimedate', 'langconfig');

        $detail = '';
        if (in_array($status, ['pending', 'running'], true)) {
            $state = (string)($job['review_status'] ?? '') === 'pending' ? self::STATE_REVIEW : self::STATE_CREATING;
        } else if ($status === 'ready' && $deletionstate === 'soft_deleted') {
            $state = (string)($job['offline_reason'] ?? '') === 'trial_ended'
                ? self::STATE_OFFLINE_UNPAID : self::STATE_OFFLINE_DELETED;
            if ($deleteafter > 0) {
                $detail = get_string('instances_detail_offline', 'bookingextension_oneclick', userdate($deleteafter, $dateformat));
            }
        } else if ($status === 'ready' && $deletionstate !== 'purged') {
            $state = $paid ? self::STATE_PAID : self::STATE_TRIAL;
            if (!$paid && $trialends > 0) {
                $days = (int)ceil(($trialends - $now) / DAYSECS);
                $detail = $days > 0
                    ? get_string('instances_detail_trial', 'bookingextension_oneclick', (object)[
                        'days' => $days,
                        'date' => userdate($trialends, $dateformat),
                    ])
                    : get_string('instances_detail_trial_over', 'bookingextension_oneclick');
            }
        } else if ($status === 'failed') {
            $state = self::STATE_FAILED;
        } else {
            $state = self::STATE_DELETED;
        }

        $online = in_array($state, [self::STATE_TRIAL, self::STATE_PAID], true);
        $sitename = trim((string)($job['site_name'] ?? ''));
        return [
            'jobid' => (int)$job['job_id'],
            'name' => $sitename !== '' ? $sitename : ($host !== '' ? $host : (string)($job['target_release'] ?? '')),
            'host' => $host,
            'url' => $host !== '' ? 'https://' . $host : '',
            'state' => $state,
            'statelabel' => get_string('instances_state_' . $state, 'bookingextension_oneclick'),
            'badge' => self::badge($state),
            'detail' => $detail,
            'paid' => $paid,
            'created' => self::to_time($job['created_at'] ?? null),
            'canopen' => $online && $host !== '',
            'candelete' => $online,
            'canrestore' => $state === self::STATE_OFFLINE_DELETED,
            'inprogress' => in_array($state, [self::STATE_REVIEW, self::STATE_CREATING], true),
            'needspayment' => $state === self::STATE_OFFLINE_UNPAID,
        ];
    }

    /**
     * Bootstrap colour of a state.
     *
     * @param string $state
     * @return string
     */
    private static function badge(string $state): string {
        switch ($state) {
            case self::STATE_PAID:
                return 'success';
            case self::STATE_TRIAL:
                return 'info';
            case self::STATE_REVIEW:
            case self::STATE_CREATING:
                return 'primary';
            case self::STATE_OFFLINE_UNPAID:
            case self::STATE_OFFLINE_DELETED:
                return 'warning';
            case self::STATE_FAILED:
                return 'danger';
            default:
                return 'secondary';
        }
    }

    /**
     * Unix time of a date the provisioner sent (ISO 8601), 0 when there is none.
     *
     * @param mixed $value
     * @return int
     */
    private static function to_time($value): int {
        if (!is_string($value) || trim($value) === '') {
            return 0;
        }
        $time = strtotime($value);
        return $time === false ? 0 : $time;
    }

    /**
     * Text for the user when the provisioner refused or could not be reached.
     *
     * @param array $result Client result.
     * @return string
     */
    private static function error_message(array $result): string {
        if ((int)($result['httpcode'] ?? 0) === 404) {
            return get_string('error_job_not_found', 'bookingextension_oneclick');
        }
        $detail = trim((string)($result['detail'] ?? ''));
        return $detail !== '' ? $detail : get_string('error_transport', 'bookingextension_oneclick');
    }
}
