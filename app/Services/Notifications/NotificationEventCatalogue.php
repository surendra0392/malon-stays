<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;

class NotificationEventCatalogue
{
    /**
     * @return array<string, array{
     *     name: string,
     *     recipient_role: string,
     *     category: NotificationCategory,
     *     channels: list<NotificationChannel>,
     *     description: string,
     *     requires_consent: bool
     * }>
     */
    public function all(): array
    {
        return [
            // ==========================================
            // Customer Authentication & Security
            // ==========================================
            'auth.account_verification' => [
                'name' => 'Email Account Verification',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::Email],
                'description' => 'Dispatched upon registration or email update with secure verification action link.',
                'requires_consent' => false,
            ],
            'auth.registration_otp' => [
                'name' => 'Customer Registration OTP',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::Email, NotificationChannel::Sms],
                'description' => 'Dispatched during registration flow with 6-digit one-time verification passcode.',
                'requires_consent' => false,
            ],
            'auth.login_otp' => [
                'name' => 'Customer Login OTP',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::Email, NotificationChannel::Sms],
                'description' => 'Dispatched during passwordless or two-factor login verification.',
                'requires_consent' => false,
            ],
            'auth.password_reset' => [
                'name' => 'Password Reset Request',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::Email],
                'description' => 'Dispatched with time-limited secure link to reset account credentials.',
                'requires_consent' => false,
            ],
            'auth.security_alert' => [
                'name' => 'Account Security Alert',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched upon suspicious access, password changes, or MFA modifications.',
                'requires_consent' => false,
            ],

            // ==========================================
            // Customer Reservations & Payments
            // ==========================================
            'reservation.submitted' => [
                'name' => 'Reservation Hold Created',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Dispatched when customer creates an inventory hold awaiting 15-minute payment confirmation.',
                'requires_consent' => false,
            ],
            'reservation.payment_required' => [
                'name' => 'Payment Required',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Dispatched with 15-minute checkout deadline and payment action link.',
                'requires_consent' => false,
            ],
            'reservation.payment_deadline_reminder' => [
                'name' => 'Payment Deadline Reminder',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Sent approximately 5 minutes before the 15-minute checkout window closes.',
                'requires_consent' => false,
            ],
            'reservation.payment_expired' => [
                'name' => 'Payment Window Expired',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when payment deadline passes without capture and inventory hold is released.',
                'requires_consent' => false,
            ],
            'reservation.confirmed' => [
                'name' => 'Booking Confirmed (Paid)',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Dispatched when payment is captured and accommodation stay is automatically confirmed.',
                'requires_consent' => false,
            ],
            'payment.captured' => [
                'name' => 'Payment Captured & Receipt',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched with official transaction receipt details when online payment is captured.',
                'requires_consent' => false,
            ],
            'payment.failed' => [
                'name' => 'Payment Failed',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms],
                'description' => 'Dispatched when online checkout attempt fails.',
                'requires_consent' => false,
            ],
            'reservation.cancelled' => [
                'name' => 'Reservation Cancelled',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms],
                'description' => 'Dispatched when booking is cancelled by guest, host, or admin.',
                'requires_consent' => false,
            ],
            'reservation.upcoming_stay' => [
                'name' => 'Upcoming Stay Reminder',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::WhatsApp],
                'description' => 'Sent 24 hours prior to 09:00 AM check-in date.',
                'requires_consent' => true,
            ],
            'reservation.early_check_in_approved' => [
                'name' => 'Early Check-In Approved',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp],
                'description' => 'Notifies the guest when a requested early arrival is approved.',
                'requires_consent' => false,
            ],
            'reservation.checked_in' => [
                'name' => 'Guest Check-In Recorded',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when partner or admin records verified guest check-in.',
                'requires_consent' => false,
            ],
            'reservation.checked_out' => [
                'name' => 'Guest Check-Out Recorded',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when partner or admin records guest check-out or early departure.',
                'requires_consent' => false,
            ],
            'reservation.no_show_reported' => [
                'name' => 'Reservation No-Show Reported',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to notify guest of a partner no-show report and dispute access.',
                'requires_consent' => false,
            ],
            'reservation.fulfillment_corrected' => [
                'name' => 'Stay Fulfillment Record Updated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when operations corrects check-in, check-out, or no-show status.',
                'requires_consent' => false,
            ],
            'reservation.extension_confirmed' => [
                'name' => 'Stay Extension Confirmed',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when an instant stay extension payment is captured and new checkout date is active.',
                'requires_consent' => false,
            ],
            'reservation.extension_expired' => [
                'name' => 'Stay Extension Payment Window Expired',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when an unpaid stay extension hold expires without affecting the original stay.',
                'requires_consent' => false,
            ],
            'reservation.extension_reconciliation_required' => [
                'name' => 'Stay Extension Reconciliation Required',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a stay extension payment requires administrative reconciliation before applying dates.',
                'requires_consent' => false,
            ],
            'refund.initiated' => [
                'name' => 'Refund Initiated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a cancellation or customer protection refund is approved and submitted.',
                'requires_consent' => false,
            ],
            'refund.completed' => [
                'name' => 'Refund Completed',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms],
                'description' => 'Dispatched when online refund completes through payment provider.',
                'requires_consent' => false,
            ],
            'review.invitation' => [
                'name' => 'Verified Review Invitation',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Sent after 08:00 AM checkout date when stay becomes review-eligible.',
                'requires_consent' => true,
            ],

            // ==========================================
            // Customer Grievances & Support
            // ==========================================
            'grievance.acknowledged' => [
                'name' => 'Customer Grievance Acknowledged',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched with unique Case Reference when a customer protection issue is lodged.',
                'requires_consent' => false,
            ],
            'grievance.status_updated' => [
                'name' => 'Grievance Status Updated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when investigation progresses, mediation notes are logged, or info requested.',
                'requires_consent' => false,
            ],
            'grievance.resolved' => [
                'name' => 'Grievance Case Resolved',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a case is resolved with outcome details or refund determination.',
                'requires_consent' => false,
            ],
            'grievance.escalated' => [
                'name' => 'Grievance Case Escalated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when case is escalated to Senior Grievance Redressal Officer.',
                'requires_consent' => false,
            ],
            'support.request_received' => [
                'name' => 'General Support Request Received',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched with ticket reference when customer submits a general support inquiry.',
                'requires_consent' => false,
            ],
            'support.status_updated' => [
                'name' => 'Support Request Updated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when support team replies or updates a support ticket status.',
                'requires_consent' => false,
            ],

            // ==========================================
            // Rewards & Loyalty
            // ==========================================
            'rewards.coupon_qualified' => [
                'name' => 'Coupon Reward Qualification',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a customer unlocks a discount coupon code.',
                'requires_consent' => true,
            ],
            'rewards.referral_attributed' => [
                'name' => 'Friend Joined via Referral',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when an invited friend registers using your unique referral code.',
                'requires_consent' => true,
            ],
            'rewards.referral_points_credited' => [
                'name' => 'Referral Reward Points Credited',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when referral reward points are added to the customer wallet after qualifying stay.',
                'requires_consent' => true,
            ],
            'rewards.points_credited' => [
                'name' => 'Stay Loyalty Points Credited',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when completed stay activates loyalty points into customer wallet.',
                'requires_consent' => true,
            ],
            'rewards.points_expiring' => [
                'name' => 'Points Expiry Warning',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched 30 days prior to unredeemed available loyalty points expiration.',
                'requires_consent' => true,
            ],
            'rewards.points_redeemed' => [
                'name' => 'Points Redemption Confirmation',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when loyalty points redemption is committed against accommodation payment.',
                'requires_consent' => false,
            ],

            // ==========================================
            // Partner / Owner Operations
            // ==========================================
            'partner.property.submitted' => [
                'name' => 'Property Verification Submission Received',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to property owner when a property verification or amendment application is submitted.',
                'requires_consent' => false,
            ],
            'partner.property.approved' => [
                'name' => 'Property Approved & Live',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to owner once administrative verification approves the property listing.',
                'requires_consent' => false,
            ],
            'partner.property.changes_requested' => [
                'name' => 'Property Review Update / Action Required',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched to owner when a property application is rejected or requires corrections.',
                'requires_consent' => false,
            ],
            'partner.reservation_received' => [
                'name' => 'Reservation Inventory Hold Notice',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Informational hold notice (non-actionable until customer payment is verified).',
                'requires_consent' => false,
            ],
            'partner.reservation_confirmed' => [
                'name' => 'Reservation Confirmed & Paid',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push, NotificationChannel::Sms, NotificationChannel::WhatsApp],
                'description' => 'Dispatched to host when customer payment is captured and physical room allocation is required.',
                'requires_consent' => false,
            ],
            'partner.reservation_extension_confirmed' => [
                'name' => 'Guest Stay Extension Confirmed',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to host when an in-stay or upcoming guest confirms an instant stay extension.',
                'requires_consent' => false,
            ],
            'partner.payment_confirmed' => [
                'name' => 'Guest Payment Confirmed',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched to host with stay financial breakdown upon guest payment capture.',
                'requires_consent' => false,
            ],
            'partner.upcoming_checkin' => [
                'name' => 'Upcoming Guest Arrival Tomorrow',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Sent to host 24 hours prior to scheduled guest check-in (09:00 AM IST).',
                'requires_consent' => false,
            ],
            'partner.fulfillment_overdue_alert' => [
                'name' => 'Stay Fulfillment Overdue Alert',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::OperationalUpdate,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Sent to host when a confirmed reservation has an overdue arrival or checkout past canonical IST time.',
                'requires_consent' => false,
            ],
            'partner.reservation_cancelled' => [
                'name' => 'Customer Booking Cancelled',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to property owner when a guest or admin cancels a reservation and inventory is released.',
                'requires_consent' => false,
            ],
            'partner.settlement_available' => [
                'name' => 'Settlement Statement Ready',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when a payout settlement statement is approved and ready for release.',
                'requires_consent' => false,
            ],
            'partner.transfer_completed' => [
                'name' => 'Settlement Transfer Completed',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when partner bank payout transfer succeeds.',
                'requires_consent' => false,
            ],
            'partner.transfer_failed' => [
                'name' => 'Settlement Transfer Failed',
                'recipient_role' => 'partner',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when partner bank payout transfer fails or requires action.',
                'requires_consent' => false,
            ],

            // ==========================================
            // Admin Operations
            // ==========================================
            'admin.customer_protection_urgent' => [
                'name' => 'Urgent Safety / Protection Escalation',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to operations administrators for safety or high-priority disputes.',
                'requires_consent' => false,
            ],
            'admin.payment_exception' => [
                'name' => 'Payment Gateway Discrepancy',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when payment capture encounters unexpected state or late payment discrepancy.',
                'requires_consent' => false,
            ],
            'admin.notification_provider_failure' => [
                'name' => 'Notification Gateway Outage',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when an external delivery provider fails transport.',
                'requires_consent' => false,
            ],
            'admin.security_alert' => [
                'name' => 'Admin Security & Access Alert',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched to Super Admins upon administrative security actions or MFA updates.',
                'requires_consent' => false,
            ],
            'admin.property_review_required' => [
                'name' => 'Property Application Awaiting Review',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched to property verification administrators when a new property or amendment is submitted.',
                'requires_consent' => false,
            ],
            'admin.refund_exception' => [
                'name' => 'Refund Processing Exception',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched to finance administrators when a gateway refund fails.',
                'requires_consent' => false,
            ],
            'admin.fulfillment_review_required' => [
                'name' => 'Stay Fulfillment Review Required',
                'recipient_role' => 'admin',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched to operations admins when a no-show or fulfillment anomaly requires review.',
                'requires_consent' => false,
            ],

            // ==========================================
            // Customer Identity Verification
            // ==========================================
            'kyc.initiated' => [
                'name' => 'Identity Verification Initiated',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when a customer initiates an identity verification session.',
                'requires_consent' => false,
            ],
            'kyc.completed' => [
                'name' => 'Identity Verification Completed',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a customer identity verification completes successfully.',
                'requires_consent' => false,
            ],
            'kyc.failed' => [
                'name' => 'Identity Verification Unsuccessful',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when a customer verification attempt fails without exposing sensitive data.',
                'requires_consent' => false,
            ],
            'kyc.manual_review_required' => [
                'name' => 'Identity Verification Queued for Manual Review',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email],
                'description' => 'Dispatched when a customer requests alternative manual identity verification.',
                'requires_consent' => false,
            ],
            'kyc.reverification_requested' => [
                'name' => 'Identity Reverification Requested',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when identity changes or admin review require reverification.',
                'requires_consent' => false,
            ],
            'kyc.revoked' => [
                'name' => 'Identity Verification Revoked',
                'recipient_role' => 'customer',
                'category' => NotificationCategory::EssentialTransactional,
                'channels' => [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Push],
                'description' => 'Dispatched when customer identity verification is revoked or withdrawn.',
                'requires_consent' => false,
            ],
        ];
    }

    /**
     * @return array{
     *     name: string,
     *     recipient_role: string,
     *     category: NotificationCategory,
     *     channels: list<NotificationChannel>,
     *     description: string,
     *     requires_consent: bool
     * }|null
     */
    public function get(string $eventType): ?array
    {
        return $this->all()[$eventType] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function byRole(string $role): array
    {
        return array_filter($this->all(), static fn ($e): bool => $e['recipient_role'] === $role);
    }
}
