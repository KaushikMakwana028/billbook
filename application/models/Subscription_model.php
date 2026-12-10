<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Subscription_model extends CI_Model
{
    public function __construct()
    {
        parent::__construct();
        date_default_timezone_set('Asia/Kolkata');
        $this->load->database();
        $this->db->query("SET time_zone = '+05:30'");
    }

    /**
     * Format a DB plan row for JSON responses.
     */
    public function format_plan_row(array $row): array
    {
        $features = [];
        if (!empty($row['features'])) {
            $decoded = json_decode((string) $row['features'], true);
            if (is_array($decoded)) {
                $features = array_values(array_filter(array_map('strval', $decoded)));
            } else {
                $features = array_values(array_filter(array_map('trim', explode("\n", (string) $row['features']))));
            }
        }

        return [
            'id'             => (int) $row['id'],
            'slug'           => (string) $row['slug'],
            'name'           => (string) $row['name'],
            'tagline'        => (string) ($row['tagline'] ?? ''),
            'duration_days'  => (int) ($row['duration_days'] ?? 30),
            'duration_label' => (string) ($row['duration_label'] ?? ''),
            'price'          => (float) ($row['price'] ?? 0),
            'original_price' => isset($row['original_price']) && $row['original_price'] !== null
                ? (float) $row['original_price']
                : null,
            'badge'          => !empty($row['badge']) ? (string) $row['badge'] : null,
            'features'       => $features,
            'is_free'        => ((int) ($row['is_free'] ?? 0)) === 1,
            'is_featured'    => ((int) ($row['is_featured'] ?? 0)) === 1,
            'sort_order'     => (int) ($row['sort_order'] ?? 0),
        ];
    }

    /**
     * Return all active plans directly from DB.
     */
    public function get_active_plans(): array
    {
        $rows = $this->db
            ->where('isActive', 1)
            ->order_by('sort_order', 'ASC')
            ->order_by('id', 'ASC')
            ->get('plans')
            ->result_array();

        $plans = [];
        foreach ($rows as $row) {
            $plans[] = $this->format_plan_row($row);
        }

        return $plans;
    }

    /**
     * Fetch a single active plan by ID.
     */
    public function get_plan_by_id(int $planId): ?array
    {
        $row = $this->db
            ->where('id', $planId)
            ->where('isActive', 1)
            ->get('plans')
            ->row_array();

        return !empty($row) ? $this->format_plan_row($row) : null;
    }

    /**
     * Compute the user's current subscription status.
     * Automatically counts the Free 30-day plan from users.created_on when no active paid plan exists.
     */
    public function get_user_subscription(int $userId): array
    {
        $user = $this->db
            ->select('id, created_on')
            ->where('id', $userId)
            ->get('users')
            ->row_array();

        $rawCreated = trim((string) ($user['created_on'] ?? ''));
        $createdOn = ($rawCreated !== '' && $rawCreated !== '0000-00-00' && strtotime($rawCreated) !== false)
            ? date('Y-m-d', strtotime($rawCreated))
            : date('Y-m-d');

        // Mark expired paid subscriptions automatically (Asia/Kolkata)
        $now = date('Y-m-d H:i:s');
        $this->db
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('end_date <', $now)
            ->update('user_subscriptions', ['status' => 'expired']);

        // Check active paid subscription
        $activeSub = $this->db
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('end_date >=', $now)
            ->order_by('end_date', 'DESC')
            ->order_by('id', 'DESC')
            ->limit(1)
            ->get('user_subscriptions')
            ->row_array();

        if (!empty($activeSub)) {
            $startTs = strtotime((string) $activeSub['start_date']);
            $endTs = strtotime((string) $activeSub['end_date']);
            $todayTs = strtotime(date('Y-m-d') . ' 00:00:00');
            $startDayTs = strtotime(substr((string) $activeSub['start_date'], 0, 10) . ' 00:00:00');

            $totalDays = max(1, (int) ($activeSub['duration_days'] ?? 30));
            $daysElapsed = max(0, (int) floor(($todayTs - $startDayTs) / 86400));
            $daysRemaining = max(1, (int) ceil(($endTs - time()) / 86400));
            $progressPercent = (int) min(100, max(0, round(($daysElapsed / $totalDays) * 100)));

            return [
                'has_active_plan'  => true,
                'status'           => 'active',
                'is_trial'         => false,
                'is_paid'          => true,
                'is_expired'       => false,
                'plan_id'          => (int) $activeSub['plan_id'],
                'plan_slug'        => (string) $activeSub['plan_slug'],
                'plan_name'        => (string) $activeSub['plan_name'],
                'amount_paid'      => (float) $activeSub['amount_paid'],
                'duration_days'    => $totalDays,
                'start_date'       => substr((string) $activeSub['start_date'], 0, 10),
                'end_date'         => substr((string) $activeSub['end_date'], 0, 10),
                'start_datetime'   => date('Y-m-d H:i:s', $startTs),
                'end_datetime'     => date('Y-m-d H:i:s', $endTs),
                'timezone'         => 'Asia/Kolkata',
                'days_total'       => $totalDays,
                'days_used'        => min($totalDays, $daysElapsed),
                'days_remaining'   => $daysRemaining,
                'progress_percent' => $progressPercent,
                'user_created_on'  => $createdOn,
                'order_id'         => $activeSub['order_id'] ?? null,
                'payment_id'       => $activeSub['payment_id'] ?? null,
            ];
        }

        // No active paid plan -> look up free plan definition from DB and count from users.created_on
        $freePlanRow = $this->db
            ->where('is_free', 1)
            ->where('isActive', 1)
            ->order_by('sort_order', 'ASC')
            ->limit(1)
            ->get('plans')
            ->row_array();

        $trialDays = !empty($freePlanRow['duration_days']) ? max(1, (int) $freePlanRow['duration_days']) : 30;
        $freePlanId = !empty($freePlanRow['id']) ? (int) $freePlanRow['id'] : 0;
        $freePlanSlug = !empty($freePlanRow['slug']) ? (string) $freePlanRow['slug'] : 'free-30-days';
        $freePlanName = !empty($freePlanRow['name']) ? (string) $freePlanRow['name'] : 'Free Trial';

        $trialStartTs = strtotime($createdOn . ' 00:00:00');
        $trialEndDate = date('Y-m-d', strtotime("+{$trialDays} days", $trialStartTs));
        $todayTs = strtotime(date('Y-m-d') . ' 00:00:00');
        $daysElapsed = max(0, (int) floor(($todayTs - $trialStartTs) / 86400));
        $daysRemaining = max(0, $trialDays - $daysElapsed);
        $progressPercent = (int) min(100, max(0, round(($daysElapsed / $trialDays) * 100)));

        // Check if user previously had a paid subscription that expired
        $lastPaid = $this->db
            ->where('user_id', $userId)
            ->order_by('end_date', 'DESC')
            ->order_by('id', 'DESC')
            ->limit(1)
            ->get('user_subscriptions')
            ->row_array();

        if (!empty($lastPaid) && strtotime((string) $lastPaid['end_date']) >= strtotime($trialEndDate)) {
            return [
                'has_active_plan'  => false,
                'status'           => 'expired',
                'is_trial'         => false,
                'is_paid'          => false,
                'is_expired'       => true,
                'plan_id'          => (int) $lastPaid['plan_id'],
                'plan_slug'        => (string) $lastPaid['plan_slug'],
                'plan_name'        => (string) $lastPaid['plan_name'],
                'amount_paid'      => (float) $lastPaid['amount_paid'],
                'duration_days'    => (int) $lastPaid['duration_days'],
                'start_date'       => substr((string) $lastPaid['start_date'], 0, 10),
                'end_date'         => substr((string) $lastPaid['end_date'], 0, 10),
                'timezone'         => 'Asia/Kolkata',
                'days_total'       => (int) $lastPaid['duration_days'],
                'days_used'        => (int) $lastPaid['duration_days'],
                'days_remaining'   => 0,
                'progress_percent' => 100,
                'user_created_on'  => $createdOn,
                'order_id'         => $lastPaid['order_id'] ?? null,
                'payment_id'       => $lastPaid['payment_id'] ?? null,
            ];
        }

        $trialActive = $daysRemaining > 0;

        return [
            'has_active_plan'  => $trialActive,
            'status'           => $trialActive ? 'trial' : 'expired',
            'is_trial'         => $trialActive,
            'is_paid'          => false,
            'is_expired'       => !$trialActive,
            'plan_id'          => $freePlanId,
            'plan_slug'        => $freePlanSlug,
            'plan_name'        => $freePlanName,
            'amount_paid'      => 0.0,
            'duration_days'    => $trialDays,
            'start_date'       => $createdOn,
            'end_date'         => $trialEndDate,
            'timezone'         => 'Asia/Kolkata',
            'days_total'       => $trialDays,
            'days_used'        => min($trialDays, $daysElapsed),
            'days_remaining'   => $daysRemaining,
            'progress_percent' => $progressPercent,
            'user_created_on'  => $createdOn,
            'order_id'         => null,
            'payment_id'       => null,
        ];
    }

    /**
     * Get recent subscription payment history for a user.
     */
    public function get_user_payment_history(int $userId, int $limit = 10): array
    {
        return $this->db
            ->select('sp.id, sp.plan_id, p.name AS plan_name, p.duration_label, sp.razorpay_order_id, sp.razorpay_payment_id, sp.amount, sp.currency, sp.status, sp.created_at')
            ->from('subscription_payments sp')
            ->join('plans p', 'p.id = sp.plan_id', 'left')
            ->where('sp.user_id', $userId)
            ->order_by('sp.id', 'DESC')
            ->limit($limit)
            ->get()
            ->result_array();
    }

    public function create_payment_order_record(
        int $userId,
        array $plan,
        string $orderId,
        float $amount,
        int $amountPaise,
        string $currency,
        array $meta = []
    ): int {
        $this->db->insert('subscription_payments', [
            'user_id'           => $userId,
            'plan_id'           => (int) $plan['id'],
            'razorpay_order_id' => $orderId,
            'amount'            => $amount,
            'amount_paise'      => $amountPaise,
            'currency'          => $currency,
            'status'            => 'created',
            'payment_meta'      => !empty($meta) ? json_encode($meta) : null,
        ]);

        return (int) $this->db->insert_id();
    }

    public function get_payment_by_order_id(string $orderId): ?array
    {
        $row = $this->db
            ->where('razorpay_order_id', $orderId)
            ->get('subscription_payments')
            ->row_array();

        return !empty($row) ? $row : null;
    }

    /**
     * Idempotently mark a Razorpay order as paid and activate user_subscriptions.
     */
    public function activate_subscription_from_payment(
        string $orderId,
        string $paymentId,
        string $signature = '',
        array $extraMeta = []
    ): array {
        $paymentRow = $this->get_payment_by_order_id($orderId);
        if (empty($paymentRow)) {
            throw new Exception('Payment order record not found.');
        }

        $userId = (int) $paymentRow['user_id'];
        $plan = $this->get_plan_by_id((int) $paymentRow['plan_id']);
        if (empty($plan)) {
            throw new Exception('Plan linked to order not found.');
        }

        // Already activated for this order?
        $existingSub = $this->db
            ->where('order_id', $orderId)
            ->where('user_id', $userId)
            ->get('user_subscriptions')
            ->row_array();

        if (!empty($existingSub)) {
            return $this->get_user_subscription($userId);
        }

        $this->db->trans_begin();

        try {
            $updatePay = [
                'status'              => 'paid',
                'razorpay_payment_id' => $paymentId,
            ];
            if ($signature !== '') {
                $updatePay['razorpay_signature'] = $signature;
            }
            if (!empty($extraMeta)) {
                $prevMeta = !empty($paymentRow['payment_meta'])
                    ? (json_decode((string) $paymentRow['payment_meta'], true) ?: [])
                    : [];
                $updatePay['payment_meta'] = json_encode(array_merge($prevMeta, $extraMeta));
            }

            $this->db
                ->where('id', (int) $paymentRow['id'])
                ->update('subscription_payments', $updatePay);

            $now = date('Y-m-d H:i:s');
            $durationDays = max(1, (int) $plan['duration_days']);

            // If user already has an active paid plan, extend from its end_date
            $currentActive = $this->db
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->where('end_date >=', $now)
                ->order_by('end_date', 'DESC')
                ->limit(1)
                ->get('user_subscriptions')
                ->row_array();

            if (!empty($currentActive)) {
                $startDate = (string) $currentActive['end_date'];
                $endDate = date('Y-m-d H:i:s', strtotime("+{$durationDays} days", strtotime($startDate)));
            } else {
                $startDate = $now;
                $endDate = date('Y-m-d H:i:s', strtotime("+{$durationDays} days"));
            }

            $this->db->insert('user_subscriptions', [
                'user_id'       => $userId,
                'plan_id'       => (int) $plan['id'],
                'plan_slug'     => $plan['slug'],
                'plan_name'     => $plan['name'],
                'amount_paid'   => (float) $paymentRow['amount'],
                'duration_days' => $durationDays,
                'start_date'    => $startDate,
                'end_date'      => $endDate,
                'payment_id'    => $paymentId,
                'order_id'      => $orderId,
                'status'        => 'active',
            ]);

            if ($this->db->trans_status() === false) {
                throw new Exception('Database transaction failed while activating subscription.');
            }

            $this->db->trans_commit();
            return $this->get_user_subscription($userId);
        } catch (Exception $e) {
            $this->db->trans_rollback();
            throw $e;
        }
    }
}
