<?php

declare(strict_types=1);

/**
 * Vale Translation Preserve List
 *
 * Keys listed here are never removed by `scripts/extract-translations.php --prune`.
 * Missing keys on this list are also added to en.json by the extractor.
 *
 * Add a key ONLY when it is referenced dynamically at runtime, e.g.
 *
 *   {{ __(order.status) }}   {{ __(action.label) }}   {{ __(nt.label) }}
 *
 * so a static scan cannot find it as a `__('literal')` call. Literal usages
 * (`__('Dashboard')`) are detected automatically and do NOT belong here.
 */

return [
    // ── Status values (post, page, product, comment, order, subscriber, campaign, automation) ──
    'active',
    'approved',
    'archived',
    'cancelled',
    'completed',
    'draft',
    'expired',
    'failed',
    'on-hold',
    'pending',
    'processing',
    'published',
    'refund_rejected',
    'refund_requested',
    'refunded',
    'scheduled',
    'sending',
    'sent',
    'shipped',
    'spam',
    'trash',
    'unlisted',
    'unsubscribed',

    // ── Admin sidebar navigation labels (config/admin-nav.php, rendered via __(item.label)) ──
    'Dashboard',
    'Users',
    'Analytics',
    'Content',
    'Pages',
    'Posts',
    'Categories',
    'Tags',
    'Media',
    'System',
    'Settings',
    'Menus',
    'Themes',
    'Fonts',
    'Comments',
    'Reviews',
    'Shop',
    'Products',
    'Membership Plans',
    'Orders',
    'Reports',
    'Coupons',
    'Forms',
    'Newsletter',
    'Subscribers',
    'Campaigns',
    'Automations',

    // ── Dashboard quick actions (admin/dashboard.twig, rendered via __(action.label)) ──
    'New Post',
    'New Page',
    'New Product',
    'New Order',
    'New Campaign',
    'Optimize',
    'Warm Cache',

    // ── Mail notification type labels (admin/settings/_mail_notifications.twig, rendered via __(nt.label)) ──
    'Order Confirmation',
    'Payment Received',
    'Order Status Update',
    'Tracking Update',
    'Order Note',
    'Invoice',
    'Payment Link',
    'Refund Request (Customer)',
    'Refund Request (Admin)',
    'Refund Reviewed',
    'Refund Auto-Approved',
    'Scheduled Task Report',
    'Low Stock Warning',
    'Subscription Welcome',
    'Subscription Trial Started',
    'Subscription Cancelled',
    'Plan Change Awaiting Approval',
    'Password Reset',
    'Email Verification',
    'Welcome Email',
    'Newsletter Confirmation',
    'New Comment',
    'New Product Review',

    // ── Miscellaneous dynamic labels ──
    'Content Types',

    // ── Theme descriptions (theme.json) ──
    'Vale default theme',
    'Dark theme for Vale - demonstrates how to build a child theme.',
    'Premium \'Elegant Tech\' theme for marketing agencies and high-end portfolios. Features glassmorphism, neon accents, and high-impact typography.',
    'Bold magazine-style theme - emerald accents, full-width grid blog, immersive post hero. Drop-in demo of a complete custom theme.',

    // ── Mail subjects built with translator?->get() (not matched by the extractor) ──
    'Refund Auto-Approved — Order #:number',

    // ── Fallback-language notice sentences (partials/_fallback_notice.twig + nova layout, rendered via __(_fallback_*_key)) ──
    'This post is also available in :language.',
    'This post is only available in :language.',
    'This page is also available in :language.',
    'This page is only available in :language.',
    'This product is also available in :language.',
    'This product is only available in :language.',
    'This form is also available in :language.',
    'This form is only available in :language.',
    'This content is also available in :language.',
    'This content is only available in :language.',

    // ── Membership interval labels (MembershipPlan::intervalLabel(), rendered via __(plan.intervalLabel)) ──
    'Per Day',
    'Per Week',
    'Per Month',
    'Per Year',

    // ── Mail template labels (MailController::templateLabel(), rendered via __(tpl.label)) ──
    'Abandoned cart',
    'Comment notification admin',
    'Comment reply',
    'Email changed',
    'Email verify',
    'Layout (Base)',
    'Order Note (Admin)',
    'Payment claim admin',
    'Payment link',
    'Refund request admin',
    'Refund request auto approved',
    'Refund request customer',
    'Refund request reviewed',
    'Review notification admin',
    'Stock warning admin',
    'Subscription cancelled',
    'Subscription welcome',
    'Tracking update',

    // ── Coupon error messages (returned from CouponValidator / admin validateAmount,
    //    translated dynamically via translator->get($result['error'])) ──
    'Percentage discount cannot exceed 100.',
    'Coupon amount cannot be negative.',
    'This coupon is only valid for memberships.',
    'This coupon requires you to be logged in.',
    'You have already reached the maximum usage limit for this coupon.',
    'This coupon is not valid for your email address.',
    'This coupon is restricted to specific email addresses. Please fill in your billing email first.',
    'This coupon is not valid for the products in your cart.',
    'This coupon cannot be used with one or more products in your cart.',
    'This coupon is not valid for the product categories in your cart.',
    'This coupon cannot be used with one or more product categories in your cart.',

    // ── Webhook event labels (OutboundWebhookService::AVAILABLE_EVENTS, translated in SettingsController) ──
    'Order paid / payment confirmed',
    'Order status changed (any transition)',
    'Post created (any status)',
    'Post published (first time going live)',
    'Post updated (existing post saved)',
    'Post deleted',
    'Product created',
    'Product updated',
    'Product deleted',
    'New user registered / created',
    'Form submitted',
    'New newsletter subscriber added',

    // ── Role names, descriptions and permission labels (DB rows rendered via __() in the roles screens) ──
    'Super Admin',
    'Admin',
    'Editor',
    'Shop Manager',
    'Author',
    'Subscriber',
    'Full system access',
    'Site administration',
    'Content management',
    'E-commerce management',
    'Create and manage own content',
    'Basic access',
    'List Users',
    'Create Users',
    'Edit Users',
    'Delete Users',
    'Manage Roles',
    'List Posts',
    'Create Posts',
    'Edit Posts',
    'Edit Others Posts',
    'Delete Posts',
    'Publish Posts',
    'List Pages',
    'Create Pages',
    'Edit Pages',
    'Delete Pages',
    'Publish Pages',
    'List Media',
    'Upload Media',
    'Delete Media',
    'List Products',
    'Create Products',
    'Edit Products',
    'Delete Products',
    'List Orders',
    'Edit Orders',
    'Delete Orders',
    'View Settings',
    'Edit Settings',
    'Manage Forms',
    'Manage Newsletter',
    'Manage Cache',
    'Manage Plugins',
    'Manage Themes',

    // ── Nav entries renamed by FlashMiddleware (rendered via __(item.label) in the sidebar) ──
    'Comments & Reviews',
    'Orders & Membership',

    // ── CPT-driven labels (built in PHP, rendered via __() in the sidebar / permission groups) ──
    ':cpt Comments',
    'CPT: :name',

    // ── Admin table headers and search placeholders (macro args resolved at runtime) ──
    'Sent',
    'Opened',
    'Clicks',
    'Recipients',
    'Opens',
    'Membership Status',
    'Subscribed',
    'Stock',

    // ── Editor block settings labels resolved through tjs() helpers ──
    'Category (optional)',
    'Tags (optional)',
    'Search roles…',

    // ── Dashboard quick action labels (FlashMiddleware, rendered via __(action.label)) ──
    'New User',
    'New Subscriber',
    'Thumbnail',

    // ── Validation messages returned by controller helpers and translated by their callers ──
    ':count submission(s) deleted.',
    ':count submission(s) marked as read.',
    ':count submission(s) updated.',
    'Checkout.com base URL must be a valid http(s) URL.',
    'Coupon amount must be a number.',
    'Delivery time must be between 1 and 365 days.',
    'Invalid billing interval.',
    'Invalid coupon target.',
    'Invalid membership duration.',
    'Invalid payment gateway.',
    'Maximum uses cannot be negative.',
    'Minimum order cannot be negative.',
    'Please enter a valid from email address.',
    'Price must be a non-negative number.',
    'Product price cannot be negative.',
    'Sale price cannot be negative.',
    'Sale price date is not a valid date.',
    'Shipping cost cannot be negative.',
    'Trial days cannot be negative.',
    'Trial price must be a non-negative number.',

    // ── Feature-disabled error page titles (errors/feature-disabled.twig, rendered via __(title)) ──
    'Blog Disabled',
    'Custom Content Types Disabled',
    'Form Builder Disabled',
    'Newsletter Disabled',
    'Not Available',
    'Pages Disabled',
    'Registration Disabled',
    'SSO Login Disabled',
    'SSO Provider Disabled',
    'Shop Disabled',

    // ── Update check failure reasons (UpdateService, translated in UpdateController) ──
    'Could not reach the update server.',
    'Unknown error.',
    'Update manifest URL is not configured.',
    'Update manifest is missing the "version" field.',
    'Update manifest is not valid JSON: :error',

    // ── System requirement descriptions (config/reference-data.php, rendered via __(desc)) ──
    'PHP Data Objects (Base database abstraction)',
    'Multibyte string handling',
    'JSON data encoding/decoding',
    'SSL/TLS for secure connections',
    'File type detection for uploads',
    'Sodium cryptography extension (required for signature verification)',
    'Zip compression (required to apply updates)',
    'Arbitrary precision mathematics (used for shop totals, VAT, coupons and gateway amounts; falls back to float math when missing)',
    'XML document parsing and manipulation',
    'Document Object Model XML extension (recommended for Twig/Dompdf)',
    'GD Graphics Library (required for thumbnail generation)',
    'Internationalization support',
    'Faster HTTP requests for payments, webhooks & APIs (automatic fallback to allow_url_fopen when missing)',
    'Opcode caching for improved PHP performance',
];
