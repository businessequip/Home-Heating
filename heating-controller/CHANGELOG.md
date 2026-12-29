# Changelog — Home Heating Controller

All notable changes to this plugin are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/).

---

## [1.6.0] — 2026-12-29

### Added
- "Heat Pump" settings tab to upload the CSV files exported by the myVAILLANT app.
- `[heat_pump]` shortcode: daily electricity used (heating and hot water), heat produced and COP.
- VRC 720 room temperature and target, hot water and outdoor temperature lines on `[heating_graph]`.
- Heat pump share on the daily views (30d and All) of `[energy_graph]`.

---

## [1.5.3] — 2026-12-26

### Fixed
- A scheduled poll or electricity fetch that has dropped out of WP-Cron is now put back on the next page load, instead of staying off until the plugin is reactivated.

### Added
- "Scheduled Poll" status on the Advanced tab: next run time, what the last cron run did, and how WP-Cron is triggered.

---

## [1.5.2] — 2026-12-23

### Changed
- Bright HTTP errors now include the date range asked for and the start of Bright's reply, so a refused request can be diagnosed.
- A refused readings request is retried a day at a time. Days Bright refuses are skipped and listed under "Last error", instead of stopping the whole fetch.

## [1.5.1] — 2026-12-22

### Fixed
- "No electricity consumption resource was found": the meter is now matched by name as well as by classifier, and each Bright entity's own resource list is checked. If nothing matches, the error lists what the account does contain.

## [1.5.0] — 2026-12-22

### Added
- Electricity usage from a Bright (Hildebrand Glowmarkt) account: half-hourly readings fetched every hour into a new `hc_energy_history` table.
- "Electricity" settings tab for the Bright login (password stored encrypted), a connection test, and a 7 / 30 / 90 day backfill.
- Shortcode `[energy_graph]`: kWh bars with the same 6h / 24h / 7d / 30d / All buttons.
- "Electricity" stepped line (average kW, right-hand axis) on `[heating_graph]`, switched on and off like a room.

## [1.4.0] — 2026-12-16

### Added
- Outdoor temperature from the Met Office Weather DataHub, saved on every poll in a new `hc_weather_history` table.
- "Outdoor Weather" settings tab for the API key and location.
- "Outdoor" dashed line on `[heating_graph]`, which can be switched on and off like a room.

## [1.3.0] — 2026-12-12

### Added
- Shortcode `[heating_graph]`: a full-width history graph with a line for each room, the same 6h / 24h / 7d / 30d / All buttons, and a switch for each room to show or hide its line (remembered in the browser).

### Changed
- Every room reading from one poll now shares a single timestamp, so rooms line up on shared graphs.

## [1.2.0] — 2026-12-12

### Added
- Hot water cylinder: shortcode `[hot_water_cylinder]` draws a cylinder filled from blue (10 °C) to red (60 °C), shaded between the top, middle and bottom thermometers, with a label and temperature for each.
- New "Hot Water Cylinder" settings tab to choose the three thermometers and name their labels.
- Cylinder readings are saved on every poll in a new `hc_cylinder_history` table, created automatically on upgrade.
- Cylinder page shows a history graph with a line for each thermometer and the same 6h / 24h / 7d / 30d / All buttons as the room graphs.
- Click or drag on the graph to redraw the cylinder as it was at that moment, with a "Back to live" button.

### Fixed
- SNZB-02LD thermometers (which report plain degrees such as "54.6") were read 100 times too low.

## [1.1.0] — 2026-12-12

### Added
- Radiator valve target temperature is saved with each reading and drawn as a dashed green step line on the room chart.
- Room cards show the valve's target temperature under the current temperature.
- Automatic database upgrade (adds `target_temp` to the history table) when the plugin files are replaced without reactivating.

## [1.0.1] — 2026-12-10

### Fixed
- eWeLink login "sign verification failed": the link now sends an HMAC-SHA256 signature of `appId_seq`, with `seq` in milliseconds.
- Security: the App Secret is no longer included (Base64 encoded) in the login URL.
- Temperatures showing as 1000 or 183 instead of about 19 or 18.3.
- TRVZB valve state now comes from `workState` (previously always unknown).

### Removed
- PKCE parameters from the login link and token exchange.
- Boiler device: no longer set per room, polled, shown on the dashboard or charted. "Heating on" now follows the radiator valve. Existing database columns are left in place.

### Changed
- Polling fetches the device list once and filters locally, instead of using an unsupported `deviceids` query.
- Polling records the real API error, and "Refresh Now" shows the result plus the raw device data for diagnosis.
- A room with no temperature sensor now uses its radiator valve's temperature.
- Room temperature now reads the `temperature` field with the right units: tenths for TRVZB, hundredths for SNZB-02D.

## [1.0.0] — 2026-10-25

### Added
- Initial release.
- eWeLink Cloud OAuth2 (PKCE) connection flow in admin settings.
- Room management: add, edit, delete rooms with drag-sortable display order.
- Per-room device assignment: temperature sensor (THR316D), radiator valve (TRVZB), boiler switch (THR316D).
- WP Cron scheduled polling — default every 5 minutes, configurable 1–60 min.
- Custom MySQL table (`{prefix}hc_history`) for unlimited temperature/heating history storage.
- Dashboard shortcode `[heating_dashboard]` — admin-only, public page URL.
- Dashboard: per-room current temperature, boiler on/off state, valve open/closed state.
- Dashboard: Chart.js temperature history graph with heating-on overlay bands.
- Dashboard: selectable timeframes — 6 h, 24 h, 7 d, 30 d, All.
- Dashboard: live card refresh every 60 seconds via AJAX.
- Dark mode support via `prefers-color-scheme: dark`.
- "Refresh Now" button in Advanced settings for immediate manual poll.
