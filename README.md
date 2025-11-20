# Discourse Murmurations WordPress Plugin

A WordPress plugin that connects to a Discourse forum, fetches user data, geocodes user locations, and generates Murmurations-compatible JSON for community mapping.

## Features

- 🌐 **Discourse API Integration**: Fetches user data from Discourse forums
- 📍 **Location Geocoding**: Converts user location strings to coordinates using OpenStreetMap/Nominatim
- 💾 **Smart Caching**: Database-based caching to avoid repeated geocoding requests
- 🗺️ **Murmurations Compatible**: Generates JSON in Murmurations v2.0.0 format
 - 🗺️ **Interactive Map Shortcode**: Built-in Leaflet map shortcode (`[murmurations_map]`) that displays Murmurations data on an interactive map with custom markers and popups
 - 🖼️ **Avatar-in-marker support**: When available, user avatars are clipped into the round portion of the marker pin for visual identification (with a conservative CORS caveat)
- ⚡ **Rate Limiting**: Respects API rate limits for both Discourse and geocoding services
- 🔄 **Scheduled Updates**: Automatic periodic updates via WordPress cron
- 🎛️ **Admin Interface**: Complete settings panel for configuration
- 🔌 **REST API**: WordPress REST API endpoints for data access

## Installation

1. Download the plugin files
2. Upload the `discourse-murmurations` folder to `/wp-content/plugins/`
3. Activate the plugin through the WordPress admin
4. Configure settings at **Settings > Discourse Murmurations**

## Development Environment

To set up a local development environment using Docker:

1. Ensure Docker and Docker Compose are installed on your system.
2. Clone or copy this repository to your local machine.
3. In the plugin directory, run:
   ```
   docker-compose up -d
   ```
4. Access WordPress at `http://localhost:8080`
5. Complete the WordPress installation wizard.
6. Activate the plugin in the WordPress admin under Plugins.
7. Configure the plugin settings as needed.

To stop the environment:
```
docker-compose down
```

This setup mounts the plugin directory into the WordPress container, so changes are reflected immediately.

## Configuration

### Discourse Settings
- **Base URL**: Your Discourse instance URL (e.g., `https://community.example.com`)
- **API Key**: Generate from Discourse Admin > API
- **API Username**: Usually "system"

### User Filtering
- **Minimum Posts**: Minimum post count required
- **Exclude Inactive**: Exclude users inactive longer than X days
- **Require Location**: Only include users with location data
- **Required Badge**: Badge slug users must have
- **Require User Field 4**: Custom user field requirement

### Geocoding
- **Rate Limit**: Requests per second for geocoding API
- **Cache TTL**: How long to cache coordinates (days)

### Output
- **Map Title**: Title for the Murmurations map
- **Map Description**: Description for the map
- **Pretty Print**: Format JSON with indentation

## Usage

### Automatic Updates
The plugin automatically updates data every 6 hours via WordPress cron.

### Manual Updates
Use the "Manual Update" button in the admin settings to trigger immediate updates.

### REST API Endpoints

#### GET `/wp-json/murmurations/v1/map`
Returns the complete Murmurations JSON data.

```json
{
  "version": "2.0.0",
  "title": "Community Map",
  "description": "Community members",
  "last_updated": "2025-10-27T10:00:00Z",
  "count": 150,
  "data": [...]
}
```

#### GET `/wp-json/murmurations/v1/users`
Returns paginated user data.

**Parameters:**
- `page`: Page number (default: 1)
- `per_page`: Users per page (default: 50)
- `has_location`: Filter users with/without coordinates

#### POST `/wp-json/murmurations/v1/update`
Triggers manual data update (admin only).

### Shortcode
Display the JSON data in a post or page:
```
[murmurations_map]
```

Shortcode attributes
- `src` — JSON source URL. Defaults to the plugin REST endpoint fallback (`/index.php?rest_route=/murmurations/v1/map`). Useful if you host a static JSON file instead.
- `width` — map width (default `85%`).
- `height` — map height (default `500px`).
- `zoom` — initial zoom level (default `2`).

Example with attributes:
```
[murmurations_map width="100%" height="600px" zoom="3"]
```

Behavior and features
- Uses Leaflet for tile rendering and OpenStreetMap tiles by default.
- Markers are rendered using a bundled SVG pin for users without avatars, and an inline SVG pin with the user's avatar clipped into the round plate when `avatar_url` is present.
- Popups show the display name, location and bio when available, plus convenient buttons to view the user's profile or website.
- Hovering a marker slightly scales it up to improve interactivity.
- Default layout is centered with a max-width container to keep the map visually pleasant on wide screens.

Fallback endpoints
- REST pretty endpoint: `/wp-json/murmurations/v1/map` (may 404 if rewrites are disabled)
- Index.php REST fallback (always accessible): `/index.php?rest_route=/murmurations/v1/map` — used by the shortcode by default
- Admin-Ajax fallback (public): `admin-ajax.php?action=murmurations_map`

Notes about avatars and CORS
Inline SVG markers embed avatar images via an `<image>` element inside the SVG. Some Discourse/host configurations may send restrictive CORS headers that prevent avatars from rendering inside inline SVGs in certain browsers. If you see missing avatars, consider one of the following:
- Enable a same-origin avatar proxy in your deployment (recommended for production reliability).
- Disable avatar-in-marker behavior (not exposed in UI yet) and fall back to the bundled SVG pin.

Troubleshooting: tile seams & fuzziness in Chrome
On some Linux/Chrome combinations you may see thin white seams between tiles or a slightly fuzzy look when the page is zoomed. The plugin includes an integer-pixel snap and a Blink-only CSS hint to reduce subpixel seams. If you still experience issues:
- Ensure Chrome is at 100% zoom for the page.
- Hard-refresh the page (Ctrl+F5) to clear cached assets.
- If needed I can make the retina/512px tile option available behind an admin toggle — this increases bandwidth but can improve crispness on some displays.

## Database Tables

The plugin creates two custom tables:

### `wp_murmurations_users`
Stores user data from Discourse with geocoding results.

### `wp_murmurations_cache`
Caches geocoding results and other temporary data.

## Security

- API keys are stored securely in WordPress options
- Admin-only access to settings and manual updates
- Input sanitization and validation
- Nonce verification for AJAX requests

## Requirements

- WordPress 5.0+
- PHP 7.4+
- MySQL 5.6+
- Active Discourse instance with API access

## Development

### File Structure
```
discourse-murmurations/
├── discourse-murmurations.php      # Main plugin file
├── includes/
│   ├── class-discourse-api.php         # Discourse API client
│   ├── class-geocoding-service.php     # Geocoding functionality
│   ├── class-murmurations-generator.php # JSON generation
│   ├── class-admin-settings.php        # Admin interface
│   └── class-cron-scheduler.php        # Scheduled updates
├── assets/
│   ├── css/admin.css                   # Admin styles
│   └── js/admin.js                     # Admin scripts
├── languages/                          # Translation files
└── README.md
```

### Hooks

#### Actions
- `murmurations_update_data`: Trigger data update
- `murmurations_cleanup_cache`: Clean expired cache

#### Filters
- `murmurations_user_filter`: Filter individual users
- `murmurations_geocode_location`: Modify geocoding behavior

## Changelog

### 1.0.0
- Initial release
- Discourse API integration
- Geocoding with OpenStreetMap
- Murmurations JSON generation
- WordPress admin interface
- REST API endpoints
- Automatic scheduling

## License

GPLv3

## Support

For support and bug reports, please use the GitHub issues page.
