=== IARF Calendar ===
Contributors: iarf
Tags: calendar, events, buddypress, iarf
Requires at least: 5.0
Tested up to: 6.5
Stable tag: 1.3.29
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Events calendar for BuddyPress and WordPress.

== Description ==

A comprehensive event calendar system for BuddyPress and WordPress. It supports single, recurring, and multi-session events, with deep integration into BuddyPress for group-specific calendars.

Features include:
*   Multiple calendar views (list, cards, full calendar)
*   Timezone support for global users
*   Event submission and moderation workflow
*   BuddyPress group integration
*   Email notifications for new events and reminders
*   Shortcode generator for flexible display options

== Installation ==

1. Upload the `iarf-calendar` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to IARF Calendar > Settings to configure the plugin.
4. Add the `[iarf-calendar]` shortcode to a page to display the calendar.

== Frequently Asked Questions ==

*   How do I display the calendar?
    *   Use the shortcode `[iarf-calendar]` on any page or post. You can customize it using the Shortcode Generator in the IARF Calendar admin menu.

== Changelog ==

= 1.3.14 =
* Add canonical event metadata, Event schema, and a public access-aware Calendar sitemap provider.
* Normalize legacy Unicode-dash event slugs with permanent redirects to their canonical URLs.
* Expose each event title as the page H1 in both server-rendered and client-rendered details.

= 1.3.11 =
* Add the canonical global and in-group Network search adapter with structured matching and responsive image derivatives.
* Treat pending and restricted Network accounts as public visitors in Calendar visibility checks.
* Improve event relevance ordering and retain legacy events whose event type is NULL.

= 1.3.5 =
* Add public event image classification and optional platform WebP derivative registration.

= 1.3.4 =
* Add all-day/date-only events and a seeded Deadline category.

= 1.3.3 =
* Feature: Add multiple organiser support for events while preserving legacy organiser display and filters.
* Enhancement: Refresh single event details layout and add admin cover image focus controls.

= 1.3.2 =
* Security: Enforce event visibility checks for public single-event REST reads and notifications.
* Performance: Cap public event collection sizes and add composite indexes for common event queries.
* Performance: Avoid loading the full calendar bundle on unrelated BuddyPress pages.
* Maintenance: Sync plugin, package, and readme versions.

= 1.2.8 =
* Refactor: Remove deprecated 'event' query var and sync plugin version to 1.2.8.
* Build: Include readme, languages, assets, templates, vendor in zip.
* Fix: Refactor shortcode generator events and enhance copy functionality.
