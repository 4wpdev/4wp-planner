# Google Calendar setup (4wp-planner)

One-way sync: **Planner → Google Calendar** (create / update / delete events when items change).

## 1. Google Cloud Console

1. Open [Google Cloud Console](https://console.cloud.google.com/)
2. Create a project (or use existing)
3. **APIs & Services → Enable APIs** → enable **Google Calendar API**
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**
5. Application type: **Web application**
6. **Authorized redirect URIs** — copy from **4WP Planner → Calendars → Redirect URI**, e.g.:

   ```
   https://style-switcher.local/wp-admin/admin.php?page=fwpp-calendars&fwpp_google_callback=1
   ```

7. Copy **Client ID** and **Client Secret**

## 2. Connect in WordPress

1. **4WP Planner → Calendars**
2. Paste Client ID + Client Secret → **Save credentials**
3. Click **Connect Google Account**
4. Approve access in Google
5. Edit a **Calendar connection** → pick target Google calendar → enable **Sync**

## 3. How sync works

| Action in Planner | Google Calendar |
|-------------------|-----------------|
| Create item with due date | Creates all-day event |
| Update item | Updates event |
| Remove due date / mark done | Deletes event |
| Delete item | Deletes event |

Items must belong to a **Project** that has a calendar connection with **Sync enabled**.

## 4. Bulk sync

**Calendars → Sync all items now** — pushes all existing items.

## Optional: wp-config constants

```php
define( 'FWPP_GOOGLE_CLIENT_ID', 'your-client-id.apps.googleusercontent.com' );
define( 'FWPP_GOOGLE_CLIENT_SECRET', 'your-secret' );
```

## Roadmap

- Import events from Google → Planner (two-way)
- Per-plan calendar mapping
- Webhook push notifications
