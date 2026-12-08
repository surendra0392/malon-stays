<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\CustomerAuthController;
use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\OtpAuthController;
use App\Http\Controllers\Api\V1\Auth\OwnerAuthController;
use App\Http\Controllers\Api\V1\Auth\OwnerOtpAuthController;
use App\Http\Controllers\Api\V1\Auth\ProfilePhoneController;
use App\Http\Controllers\Api\V1\Customer\CustomerDeviceController;
use App\Http\Controllers\Api\V1\Customer\CustomerKycController;
use App\Http\Controllers\Api\V1\Customer\CustomerNotificationController;
use App\Http\Controllers\Api\V1\Customer\CustomerPaymentController;
use App\Http\Controllers\Api\V1\Customer\CustomerProfileController;
use App\Http\Controllers\Api\V1\Customer\CustomerProtectionController;
use App\Http\Controllers\Api\V1\Customer\CustomerReservationController;
use App\Http\Controllers\Api\V1\Customer\CustomerReviewController;
use App\Http\Controllers\Api\V1\Customer\CustomerRewardsController;
use App\Http\Controllers\Api\V1\Customer\CustomerStayExtensionController;
use App\Http\Controllers\Api\V1\Customer\CustomerSupportTicketController;
use App\Http\Controllers\Api\V1\Customer\CustomerWishlistController;
use App\Http\Controllers\Api\V1\Owner\OwnerAmenityController;
use App\Http\Controllers\Api\V1\Owner\OwnerAvailabilityBlockController;
use App\Http\Controllers\Api\V1\Owner\OwnerCaseController;
use App\Http\Controllers\Api\V1\Owner\OwnerDashboardController;
use App\Http\Controllers\Api\V1\Owner\OwnerDeviceController;
use App\Http\Controllers\Api\V1\Owner\OwnerFinancialController;
use App\Http\Controllers\Api\V1\Owner\OwnerMediaController;
use App\Http\Controllers\Api\V1\Owner\OwnerNotificationController;
use App\Http\Controllers\Api\V1\Owner\OwnerPricingController;
use App\Http\Controllers\Api\V1\Owner\OwnerProfileController;
use App\Http\Controllers\Api\V1\Owner\OwnerPropertyController;
use App\Http\Controllers\Api\V1\Owner\OwnerReservationController;
use App\Http\Controllers\Api\V1\Owner\OwnerReviewController;
use App\Http\Controllers\Api\V1\Owner\OwnerRoomController;
use App\Http\Controllers\Api\V1\Owner\OwnerRoomTypeController;
use App\Http\Controllers\Api\V1\Public\PublicCategoryController;
use App\Http\Controllers\Api\V1\Public\PublicCityController;
use App\Http\Controllers\Api\V1\Public\PublicConfigController;
use App\Http\Controllers\Api\V1\Public\PublicContentController;
use App\Http\Controllers\Api\V1\Public\PublicGeocodeController;
use App\Http\Controllers\Api\V1\Public\PublicGuestContactValidationController;
use App\Http\Controllers\Api\V1\Public\PublicLocationController;
use App\Http\Controllers\Api\V1\Public\PublicPropertyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('owner/case-downloads/{reference}/{message}', [OwnerCaseController::class, 'downloadAttachment'])->whereNumber('message')->middleware(['signed', 'throttle:60,1'])->name('api.v1.owner.case-downloads.show');
    Route::get('customer/case-downloads/{reference}/{message}', [CustomerProtectionController::class, 'downloadAttachment'])->whereNumber('message')->middleware(['signed', 'throttle:60,1'])->name('api.v1.customer.case-downloads.show');
    // 1. Public Marketplace Endpoints (Search & Catalog Rate-Limited to 120/min)
    Route::prefix('public')->middleware('throttle:api-search')->group(function (): void {
        Route::get('config', PublicConfigController::class)->name('api.v1.public.config');
        Route::get('categories', [PublicCategoryController::class, 'index'])->name('api.v1.public.categories.index');
        Route::get('cities', [PublicCityController::class, 'index'])->name('api.v1.public.cities.index');
        Route::get('cities/{slug}', [PublicCityController::class, 'show'])->name('api.v1.public.cities.show');
        Route::get('properties', [PublicPropertyController::class, 'index'])->name('api.v1.public.properties.index');
        Route::get('properties/{slug}', [PublicPropertyController::class, 'show'])->name('api.v1.public.properties.show');
        Route::get('properties/{slug}/reviews', [PublicPropertyController::class, 'reviews'])->name('api.v1.public.properties.reviews');
        Route::post('properties/{property}/quote', [PublicPropertyController::class, 'quote'])->name('api.v1.public.properties.quote');
        Route::get('geocode/reverse', [PublicGeocodeController::class, 'reverse'])
            ->middleware('throttle:30,1')
            ->name('api.v1.public.geocode.reverse');
        Route::match(['get', 'post'], 'validate-contact', PublicGuestContactValidationController::class)
            ->middleware('throttle:30,1')
            ->name('api.v1.public.validate-contact');
        Route::get('locations/autocomplete', PublicLocationController::class)
            ->middleware('throttle:30,1')
            ->name('api.v1.public.locations.autocomplete');

        // CMS Content
        Route::get('pages/{slug}', [PublicContentController::class, 'page'])->name('api.v1.public.pages.show');
        Route::get('blog', [PublicContentController::class, 'blogIndex'])->name('api.v1.public.blog.index');
        Route::get('blog/{slug}', [PublicContentController::class, 'blogShow'])->name('api.v1.public.blog.show');
        Route::get('faqs', [PublicContentController::class, 'faqs'])->name('api.v1.public.faqs');
        Route::get('banners', [PublicContentController::class, 'banners'])->name('api.v1.public.banners');
        Route::post('contact', [PublicContentController::class, 'contact'])
            ->middleware('throttle:5,1')
            ->name('api.v1.public.contact');
    });

    // 2. Authentication: Separate Customer & Owner flows
    Route::get('auth/features', [OtpAuthController::class, 'features'])->middleware('throttle:60,1')->name('api.v1.auth.features');
    Route::prefix('auth/customer')->group(function (): void {
        Route::post('register', [CustomerAuthController::class, 'register'])->middleware('throttle:api-auth')->name('api.v1.auth.customer.register');
        Route::post('login', [CustomerAuthController::class, 'login'])->middleware('throttle:api-auth')->name('api.v1.auth.customer.login');
        Route::post('request-otp', [OtpAuthController::class, 'requestOtp'])->middleware('throttle:api-auth')->name('api.v1.auth.otp.request');
        Route::post('verify-otp', [OtpAuthController::class, 'verifyOtp'])->middleware('throttle:api-auth')->name('api.v1.auth.otp.verify');
        Route::post('complete-registration', [OtpAuthController::class, 'completeRegistration'])->middleware('throttle:api-auth')->name('api.v1.auth.otp.complete-registration');
        Route::post('forgot-password', [ForgotPasswordController::class, 'customerForgotPassword'])->middleware('throttle:api-auth')->name('api.v1.auth.customer.forgot-password');

        Route::middleware(['auth:sanctum', 'auth.customer'])->group(function (): void {
            Route::post('logout', [CustomerAuthController::class, 'logout'])->name('api.v1.auth.customer.logout');
            Route::post('revoke-all', [CustomerAuthController::class, 'revokeAll'])->name('api.v1.auth.customer.revoke-all');
            Route::get('tokens', [CustomerAuthController::class, 'tokens'])->name('api.v1.auth.customer.tokens');
            Route::delete('tokens/{tokenId}', [CustomerAuthController::class, 'deleteToken'])->name('api.v1.auth.customer.tokens.delete');
        });
    });

    Route::prefix('auth/owner')->group(function (): void {
        Route::post('register', [OwnerAuthController::class, 'register'])->middleware('throttle:api-auth')->name('api.v1.auth.owner.register');
        Route::post('login', [OwnerAuthController::class, 'login'])->middleware('throttle:api-auth')->name('api.v1.auth.owner.login');
        Route::post('forgot-password', [ForgotPasswordController::class, 'ownerForgotPassword'])->middleware('throttle:api-auth')->name('api.v1.auth.owner.forgot-password');
        Route::post('request-otp', [OwnerOtpAuthController::class, 'requestOtp'])->middleware('throttle:api-auth')->name('api.v1.auth.owner.otp.request');
        Route::post('verify-otp', [OwnerOtpAuthController::class, 'verifyOtp'])->middleware('throttle:api-auth')->name('api.v1.auth.owner.otp.verify');

        Route::middleware(['auth:sanctum', 'auth.owner'])->group(function (): void {
            Route::post('logout', [OwnerAuthController::class, 'logout'])->name('api.v1.auth.owner.logout');
            Route::post('revoke-all', [OwnerAuthController::class, 'revokeAll'])->name('api.v1.auth.owner.revoke-all');
            Route::get('tokens', [OwnerAuthController::class, 'tokens'])->name('api.v1.auth.owner.tokens');
            Route::delete('tokens/{tokenId}', [OwnerAuthController::class, 'deleteToken'])->name('api.v1.auth.owner.tokens.delete');
        });
    });

    // 3. Customer Authenticated Operations
    Route::prefix('customer')->middleware(['auth:sanctum', 'auth.customer'])->group(function (): void {
        // Profile
        Route::get('profile', [CustomerProfileController::class, 'show'])->name('api.v1.customer.profile.show');
        Route::put('profile', [CustomerProfileController::class, 'update'])->name('api.v1.customer.profile.update');
        Route::post('profile/phone/request-otp', [ProfilePhoneController::class, 'requestOtp'])->middleware('throttle:api-auth')->name('api.v1.customer.profile.phone.request');
        Route::post('profile/phone/verify-otp', [ProfilePhoneController::class, 'verifyOtp'])->middleware('throttle:api-auth')->name('api.v1.customer.profile.phone.verify');
        Route::put('password', [CustomerProfileController::class, 'updatePassword'])->name('api.v1.customer.password.update');
        Route::delete('account', [CustomerProfileController::class, 'destroy'])->name('api.v1.customer.account.destroy');
        Route::post('email/verification-notification', [CustomerProfileController::class, 'resendVerification'])
            ->middleware('throttle:6,1')
            ->name('api.v1.customer.verification.send');

        // Digital Identity Verification
        Route::get('kyc/status', [CustomerKycController::class, 'status'])->name('api.v1.customer.kyc.status');
        Route::get('kyc/methods', [CustomerKycController::class, 'methods'])->name('api.v1.customer.kyc.methods');
        Route::post('kyc/sessions', [CustomerKycController::class, 'createSession'])
            ->middleware(['verified', 'throttle:kyc-initiate'])
            ->name('api.v1.customer.kyc.sessions.store');
        Route::get('kyc/sessions/{reference}', [CustomerKycController::class, 'showSession'])->name('api.v1.customer.kyc.sessions.show');
        Route::post('kyc/sessions/{reference}/cancel', [CustomerKycController::class, 'cancelSession'])->name('api.v1.customer.kyc.sessions.cancel');
        Route::post('kyc/consent/withdraw', [CustomerKycController::class, 'withdrawConsent'])->name('api.v1.customer.kyc.consent.withdraw');

        // Reservations
        Route::get('reservations', [CustomerReservationController::class, 'index'])->name('api.v1.customer.reservations.index');
        Route::post('reservations/quote/{property}', [CustomerReservationController::class, 'quote'])->name('api.v1.customer.reservations.quote');
        Route::post('reservations', [CustomerReservationController::class, 'store'])->middleware('verified')->name('api.v1.customer.reservations.store');
        Route::get('reservations/{reference}', [CustomerReservationController::class, 'show'])->name('api.v1.customer.reservations.show');
        Route::post('reservations/{reference}/cancel', [CustomerReservationController::class, 'cancel'])->name('api.v1.customer.reservations.cancel');

        // Instant Stay Extensions
        Route::get('reservations/{reference}/extensions/options', [CustomerStayExtensionController::class, 'options'])->name('api.v1.customer.reservations.extensions.options');
        Route::post('reservations/{reference}/extensions', [CustomerStayExtensionController::class, 'store'])->middleware(['verified', 'throttle:20,1'])->name('api.v1.customer.reservations.extensions.store');
        Route::post('reservations/{reference}/extensions/{extensionReference}/payment/initiate', [CustomerStayExtensionController::class, 'initiatePayment'])->middleware(['verified', 'throttle:20,1'])->name('api.v1.customer.reservations.extensions.payment.initiate');
        Route::post('reservations/{reference}/extensions/{extensionReference}/payment/verify', [CustomerStayExtensionController::class, 'verifyPayment'])->middleware(['verified', 'throttle:30,1'])->name('api.v1.customer.reservations.extensions.payment.verify');
        Route::get('reservations/{reference}/extensions/{extensionReference}/payment/status', [CustomerStayExtensionController::class, 'paymentStatus'])->name('api.v1.customer.reservations.extensions.payment.status');
        Route::post('reservations/{reference}/extensions/{extensionReference}/cancel', [CustomerStayExtensionController::class, 'cancel'])->middleware(['verified', 'throttle:20,1'])->name('api.v1.customer.reservations.extensions.cancel');

        // Payments (Authoritative backend verification)
        Route::post('reservations/{reference}/payment/initiate', [CustomerPaymentController::class, 'initiate'])->middleware('verified')->name('api.v1.customer.payment.initiate');
        Route::post('reservations/{reference}/payment/verify', [CustomerPaymentController::class, 'verify'])->middleware('verified')->name('api.v1.customer.payment.verify');
        Route::get('reservations/{reference}/payment/status', [CustomerPaymentController::class, 'status'])->name('api.v1.customer.payment.status');

        // Reviews
        Route::get('reviews', [CustomerReviewController::class, 'index'])->name('api.v1.customer.reviews.index');
        Route::get('reviews/eligible', [CustomerReviewController::class, 'eligible'])->name('api.v1.customer.reviews.eligible');
        Route::post('reviews/{reference}', [CustomerReviewController::class, 'store'])->name('api.v1.customer.reviews.store');

        // Customer Protection Cases
        Route::post('relocations/{relocation}/decision', [CustomerProtectionController::class, 'decideRelocation'])->whereNumber('relocation')->middleware('verified')->name('api.v1.customer.relocations.decision');
        Route::get('cases', [CustomerProtectionController::class, 'index'])->name('api.v1.customer.cases.index');
        Route::post('cases', [CustomerProtectionController::class, 'store'])->name('api.v1.customer.cases.store');
        Route::get('cases/{reference}', [CustomerProtectionController::class, 'show'])->name('api.v1.customer.cases.show');
        Route::get('cases/{reference}/messages/{message}/attachment', [CustomerProtectionController::class, 'downloadAttachment'])->whereNumber('message')->name('api.v1.customer.cases.messages.attachment');
        Route::post('cases/{reference}/messages', [CustomerProtectionController::class, 'addMessage'])->name('api.v1.customer.cases.messages.store');

        // General Customer Helpdesk Tickets
        Route::get('support-tickets', [CustomerSupportTicketController::class, 'index'])->name('api.v1.customer.support-tickets.index');
        Route::post('support-tickets', [CustomerSupportTicketController::class, 'store'])->name('api.v1.customer.support-tickets.store');
        Route::get('support-tickets/{reference}', [CustomerSupportTicketController::class, 'show'])->name('api.v1.customer.support-tickets.show');
        Route::post('support-tickets/{reference}/messages', [CustomerSupportTicketController::class, 'addMessage'])->name('api.v1.customer.support-tickets.messages.store');
        Route::post('support-tickets/{reference}/close', [CustomerSupportTicketController::class, 'close'])->name('api.v1.customer.support-tickets.close');

        // In-App Notifications & Communication Preferences
        Route::get('notifications', [CustomerNotificationController::class, 'index'])->name('api.v1.customer.notifications.index');
        Route::get('notifications/unread-count', [CustomerNotificationController::class, 'unreadCount'])->name('api.v1.customer.notifications.unread-count');
        Route::get('notifications/preferences', [CustomerNotificationController::class, 'preferences'])->name('api.v1.customer.notifications.preferences');
        Route::put('notifications/preferences', [CustomerNotificationController::class, 'updatePreferences'])->name('api.v1.customer.notifications.preferences.update');
        Route::post('notifications/{id}/read', [CustomerNotificationController::class, 'markRead'])->name('api.v1.customer.notifications.read');
        Route::post('notifications/mark-all-read', [CustomerNotificationController::class, 'markAllRead'])->name('api.v1.customer.notifications.mark-all-read');

        // Push Device Registration
        Route::post('devices/register', [CustomerDeviceController::class, 'register'])
            ->middleware('throttle:30,1')
            ->name('api.v1.customer.devices.register');
        Route::delete('devices/unregister', [CustomerDeviceController::class, 'unregister'])
            ->middleware('throttle:30,1')
            ->name('api.v1.customer.devices.unregister');

        // Wishlist
        Route::get('wishlist', [CustomerWishlistController::class, 'index'])->name('api.v1.customer.wishlist.index');
        Route::post('wishlist/{property}', [CustomerWishlistController::class, 'store'])->name('api.v1.customer.wishlist.store');
        Route::post('wishlist/{property}/toggle', [CustomerWishlistController::class, 'toggle'])->name('api.v1.customer.wishlist.toggle');
        Route::delete('wishlist/{property}', [CustomerWishlistController::class, 'destroy'])->name('api.v1.customer.wishlist.destroy');

        // Rewards & Loyalty Ecosystem
        Route::get('rewards/overview', [CustomerRewardsController::class, 'overview'])->name('api.v1.customer.rewards.overview');
        Route::get('rewards/points', [CustomerRewardsController::class, 'points'])->name('api.v1.customer.rewards.points');
        Route::get('rewards/points/ledger', [CustomerRewardsController::class, 'ledger'])->name('api.v1.customer.rewards.points.ledger');
        Route::get('rewards/referrals', [CustomerRewardsController::class, 'referrals'])->name('api.v1.customer.rewards.referrals');
        Route::get('rewards/coupons', [CustomerRewardsController::class, 'coupons'])->name('api.v1.customer.rewards.coupons');
        Route::get('coupons', [CustomerRewardsController::class, 'coupons'])->name('api.v1.customer.coupons.index');
        Route::post('coupons/validate', [CustomerRewardsController::class, 'validateCoupon'])->name('api.v1.customer.coupons.validate');
        Route::post('rewards/quote', [CustomerRewardsController::class, 'quotePromotions'])->name('api.v1.customer.rewards.quote');
    });

    Route::post('checkout/quote-promotions', [CustomerRewardsController::class, 'quotePromotions'])->middleware(['auth:sanctum', 'auth.customer'])->name('api.v1.checkout.quote-promotions');

    // 4. Owner / Partner Authenticated Operations
    Route::prefix('owner')->middleware(['auth:sanctum', 'auth.owner'])->group(function (): void {
        // Profile & Security
        Route::get('profile', [OwnerProfileController::class, 'show'])->name('api.v1.owner.profile.show');
        Route::put('profile', [OwnerProfileController::class, 'update'])->name('api.v1.owner.profile.update');
        Route::post('profile/phone/request-otp', [ProfilePhoneController::class, 'requestOtp'])->middleware('throttle:api-auth')->name('api.v1.owner.profile.phone.request');
        Route::post('profile/phone/verify-otp', [ProfilePhoneController::class, 'verifyOtp'])->middleware('throttle:api-auth')->name('api.v1.owner.profile.phone.verify');
        Route::put('password', [OwnerProfileController::class, 'updatePassword'])->name('api.v1.owner.password.update');
        Route::delete('account', [OwnerProfileController::class, 'destroy'])->name('api.v1.owner.account.destroy');

        // Dashboard
        Route::get('dashboard', OwnerDashboardController::class)->name('api.v1.owner.dashboard');

        // Properties
        Route::get('properties', [OwnerPropertyController::class, 'index'])->name('api.v1.owner.properties.index');
        Route::post('properties', [OwnerPropertyController::class, 'store'])->name('api.v1.owner.properties.store');
        Route::get('reference-data', [OwnerPropertyController::class, 'referenceData'])->name('api.v1.owner.reference-data');
        Route::get('properties/{id}', [OwnerPropertyController::class, 'show'])->name('api.v1.owner.properties.show');
        Route::put('properties/{id}', [OwnerPropertyController::class, 'update'])->name('api.v1.owner.properties.update');
        Route::post('properties/{id}/submit-verification', [OwnerPropertyController::class, 'submitVerification'])->name('api.v1.owner.properties.submit-verification');
        Route::get('properties/{id}/verification-status', [OwnerPropertyController::class, 'verificationStatus'])->name('api.v1.owner.properties.verification-status');
        Route::get('properties/{id}/documents', [OwnerPropertyController::class, 'documents'])->name('api.v1.owner.properties.documents.index');
        Route::post('properties/{id}/documents', [OwnerPropertyController::class, 'uploadDocument'])->name('api.v1.owner.properties.documents.store');
        Route::delete('properties/{id}/documents/{documentId}', [OwnerPropertyController::class, 'deleteDocument'])->name('api.v1.owner.properties.documents.destroy');

        // Property Room Types
        Route::get('properties/{id}/room-types', [OwnerRoomTypeController::class, 'index'])->name('api.v1.owner.properties.room-types.index');
        Route::post('properties/{id}/room-types', [OwnerRoomTypeController::class, 'store'])->name('api.v1.owner.properties.room-types.store');
        Route::put('properties/{id}/room-types/{roomTypeId}', [OwnerRoomTypeController::class, 'update'])->name('api.v1.owner.properties.room-types.update');
        Route::delete('properties/{id}/room-types/{roomTypeId}', [OwnerRoomTypeController::class, 'destroy'])->name('api.v1.owner.properties.room-types.destroy');

        // Physical Rooms
        Route::get('properties/{id}/rooms', [OwnerRoomController::class, 'rooms'])->name('api.v1.owner.properties.rooms');
        Route::post('properties/{id}/rooms', [OwnerRoomController::class, 'store'])->name('api.v1.owner.properties.rooms.store');
        Route::put('properties/{id}/rooms/{roomId}', [OwnerRoomController::class, 'update'])->name('api.v1.owner.properties.rooms.update');
        Route::patch('properties/{id}/rooms/{roomId}/status', [OwnerRoomController::class, 'updateStatus'])->name('api.v1.owner.properties.rooms.status');

        // Pricing, Rate Plans & Food Inclusions
        Route::get('properties/{id}/pricing', [OwnerPricingController::class, 'show'])->name('api.v1.owner.properties.pricing.show');
        Route::put('properties/{id}/pricing', [OwnerPricingController::class, 'update'])->name('api.v1.owner.properties.pricing.update');

        // Availability Blocks
        Route::get('properties/{id}/availability-blocks', [OwnerAvailabilityBlockController::class, 'index'])->name('api.v1.owner.properties.availability-blocks.index');
        Route::post('properties/{id}/availability-blocks', [OwnerAvailabilityBlockController::class, 'store'])->name('api.v1.owner.properties.availability-blocks.store');
        Route::delete('properties/{id}/availability-blocks/{blockId}', [OwnerAvailabilityBlockController::class, 'destroy'])->name('api.v1.owner.properties.availability-blocks.destroy');

        // Photographs & Media
        Route::get('properties/{id}/media', [OwnerMediaController::class, 'index'])->name('api.v1.owner.properties.media.index');
        Route::post('properties/{id}/media', [OwnerMediaController::class, 'store'])->name('api.v1.owner.properties.media.store');
        Route::put('properties/{id}/media/{mediaId}', [OwnerMediaController::class, 'update'])->name('api.v1.owner.properties.media.update');
        Route::post('properties/{id}/media/reorder', [OwnerMediaController::class, 'reorder'])->name('api.v1.owner.properties.media.reorder');
        Route::delete('properties/{id}/media/{mediaId}', [OwnerMediaController::class, 'destroy'])->name('api.v1.owner.properties.media.destroy');

        // Amenities
        Route::get('properties/{id}/amenities', [OwnerAmenityController::class, 'index'])->name('api.v1.owner.properties.amenities.index');
        Route::post('properties/{id}/amenities', [OwnerAmenityController::class, 'store'])->name('api.v1.owner.properties.amenities.store');
        Route::delete('properties/{id}/amenities/{amenityAssignmentId}', [OwnerAmenityController::class, 'destroy'])->name('api.v1.owner.properties.amenities.destroy');

        // Reservations
        Route::get('reservations', [OwnerReservationController::class, 'index'])->name('api.v1.owner.reservations.index');
        Route::get('reservations/{reference}', [OwnerReservationController::class, 'show'])->name('api.v1.owner.reservations.show');
        Route::post('reservations/{reference}/approve-early-check-in', [OwnerReservationController::class, 'approveEarlyCheckIn'])->name('api.v1.owner.reservations.approve-early-check-in');
        Route::post('reservations/{reference}/check-in', [OwnerReservationController::class, 'checkIn'])->name('api.v1.owner.reservations.check-in');
        Route::post('reservations/{reference}/check-out', [OwnerReservationController::class, 'checkOut'])->name('api.v1.owner.reservations.check-out');
        Route::post('reservations/{reference}/no-show', [OwnerReservationController::class, 'noShow'])->name('api.v1.owner.reservations.no-show');
        Route::post('reservations/{reference}/allocate', [OwnerRoomController::class, 'allocate'])->name('api.v1.owner.reservations.allocate');

        // Reviews
        Route::get('reviews', [OwnerReviewController::class, 'index'])->name('api.v1.owner.reviews.index');
        Route::post('reviews/{id}/response', [OwnerReviewController::class, 'respond'])->name('api.v1.owner.reviews.response');

        // Financial Profile, Settlements & Commission Agreements
        Route::get('financial/summary', [OwnerFinancialController::class, 'summary'])->name('api.v1.owner.financial.summary');
        Route::get('financial/settlements', [OwnerFinancialController::class, 'settlements'])->name('api.v1.owner.financial.settlements');
        Route::get('settlements', [OwnerFinancialController::class, 'settlements'])->name('api.v1.owner.settlements.index');
        Route::get('settlements/summary', [OwnerFinancialController::class, 'summary'])->name('api.v1.owner.settlements.summary');
        Route::get('settlements/{reference}', [OwnerFinancialController::class, 'show'])->name('api.v1.owner.settlements.show');
        Route::get('financial-profile', [OwnerFinancialController::class, 'profile'])->name('api.v1.owner.financial-profile.show');
        Route::put('financial-profile', [OwnerFinancialController::class, 'updateProfile'])->name('api.v1.owner.financial-profile.update');
        Route::get('commission-agreements', [OwnerFinancialController::class, 'agreements'])->name('api.v1.owner.commission-agreements.index');
        Route::post('commission-agreements/{id}/accept', [OwnerFinancialController::class, 'acceptAgreement'])->name('api.v1.owner.commission-agreements.accept');

        // Customer Protection & Support Cases
        Route::get('cases', [OwnerCaseController::class, 'index'])->name('api.v1.owner.cases.index');
        Route::get('cases/{reference}', [OwnerCaseController::class, 'show'])->name('api.v1.owner.cases.show');
        Route::get('cases/{reference}/messages/{message}/attachment', [OwnerCaseController::class, 'downloadAttachment'])->whereNumber('message')->name('api.v1.owner.cases.messages.attachment');
        Route::post('cases/{reference}/messages', [OwnerCaseController::class, 'addMessage'])->name('api.v1.owner.cases.messages.store');

        // In-App Notifications
        Route::get('notifications', [OwnerNotificationController::class, 'index'])->name('api.v1.owner.notifications.index');
        Route::get('notifications/unread-count', [OwnerNotificationController::class, 'unreadCount'])->name('api.v1.owner.notifications.unread-count');
        Route::get('notifications/preferences', [OwnerNotificationController::class, 'preferences'])->name('api.v1.owner.notifications.preferences');
        Route::put('notifications/preferences', [OwnerNotificationController::class, 'updatePreferences'])->name('api.v1.owner.notifications.preferences.update');
        Route::post('notifications/{id}/read', [OwnerNotificationController::class, 'markRead'])->name('api.v1.owner.notifications.read');
        Route::post('notifications/mark-all-read', [OwnerNotificationController::class, 'markAllRead'])->name('api.v1.owner.notifications.mark-all-read');

        // Push Device Registration
        Route::post('devices/register', [OwnerDeviceController::class, 'register'])
            ->middleware('throttle:30,1')
            ->name('api.v1.owner.devices.register');
        Route::delete('devices/unregister', [OwnerDeviceController::class, 'unregister'])
            ->middleware('throttle:30,1')
            ->name('api.v1.owner.devices.unregister');
    });
});
