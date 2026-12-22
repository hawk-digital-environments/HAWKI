# Dot Env

## HAWKI 2: Configuration environment variables

HAWKI 2 is built with the Laravel framework for PHP. This allows to configure the application by editing the *.php files in the config directory. However, by default these files are written in such a way that most settings can also be changed with environment variables. This is handy because changing the config files would mean to change the HAWKI 2 source code, since these files are managed in the HAWKI git repository and also contained in the installation packages. Environment variables, however, are set in the OS (or your hosting environment).

Additionally, Laravel reads the contents of a .env file in the project root directory to override the environment variables. This file is not contained in the HAWKI installation as it is meant for developers and administrators to set their local configuration values.

This file is a template for the .env file. It documents all relevant settings, their allowed values and their defaults. Simply copy this file (don't just rename it) to a new file called .env and change the values as needed. The pre-set values will provide a sensible configuration for a "localhost deployment" for developers. Commented out settings are not strictly needed and usually contain the default values found in the config/*.php files.


> **Important:** the .env example file includes several unused variables which are left in the file only for future development plans or as guidelines for community developers (such as AWS, Redis, Pusher and many more attributes). These variables can be ignored or removed if you prefer so.

## Global Application Settings

| Variable               | Default Value         | Description                                                                                                                                                                                             |
|------------------------|-----------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| PROJECT_NAME           | hawki2                | URL-safe name of the project (lowercase, no spaces, no special characters) used for naming docker containers                                                                                            |
| APP_NAME               | HAWKI2                | Application name, can be anything you like                                                                                                                                                              |
| APP_ENV                | local                 | Deployment type: "local", "staging" or "production"                                                                                                                                                     |
| APP_URL                | http://127.0.0.1:8000 | Public URL to access the web interface                                                                                                                                                                  |
| APP_TRUSTED_PROXIES    |                       | Comma separated list of trusted proxy IP addresses (see below)                                                                                                                                          |
| APP_DEBUG              | true                  | Enable debug output: "true" or "false"                                                                                                                                                                  |
| APP_TIMEZONE           | CET                   | Timezone of the web server                                                                                                                                                                              |
| APP_LOCALE             | de_DE                 | Default language of the user interface (de_DE, en_US)                                                                                                                                                   |
| APP_FALLBACK_LOCALE    | en_US                 | Fallback language (for any missing translations)                                                                                                                                                        |
| APP_FAKER_LOCALE       | de_DE                 | Laravel faker locale for testing data generation                                                                                                                                                        |
| APP_KEY                |                       | Encryption key: base64 encoded 32-byte key (generate with `php artisan key:generate`)                                                                                                                   |
| APP_PREVIOUS_KEYS      |                       | Comma separated list of previously used encryption keys                                                                                                                                                 |
| APP_MAINTENANCE_DRIVER | cache                 | Maintenance mode driver: "cache" or "file" - "cache" allows setting maintenance mode across multiple machines                                                                                           |
| APP_MAINTENANCE_STORE  | database              | Maintenance mode storage: "database" or "file"                                                                                                                                                          |
| APP_CACHE_BUSTER       |                       | Custom version string to include when generating the cache buster hash for JS/CSS assets. This is OPTIONAL -> helps if you build your own HAWKI version and want to ensure users get the latest assets. |
| AI_MENTION_HANDLE      | hawki                 | Handle to mention AI in group chats (without @ symbol)                                                                                                                                                  |

#### APP_TRUSTED_PROXIES

When running your applications behind a load balancer that terminates TLS / SSL certificates, you may notice your application sometimes does not generate HTTPS links. Typically this is because your application is being forwarded traffic from your load balancer on port 80 and does not know it should generate secure links.

To solve this, you need to configure the application to trust the proxy (load balancer) that is forwarding the traffic. This is done by setting the `APP_TRUSTED_PROXIES` variable to the IP address of your load balancer. You can find this IP address in your load balancer configuration or by checking the incoming request headers.

To dive deeper into this topic, please refer to the [Laravel documentation on trusted proxies](https://laravel.com/docs/12.x/requests#configuring-trusted-proxies)

## Database Server

HAWKI uses a database to save chats and other data. For this a relation SQL database like MariaDB (MySQL) or Postgres should be used in production. For local development SQLite provides a zero-config default solution (but note that SQLite is single-user only and stores all data in a single file).

> ***IMPORTANT:*** When using a database other than SQLite set DB_DATABASE to a sensible value. Because the default value in config/database.php is "laravel" which is less clear and could at least in theory already be in use by other applications.

| Variable                    | Default Value      | Description                                                                                              |
|-----------------------------|--------------------|----------------------------------------------------------------------------------------------------------|
| DB_CONNECTION               | mysql              | Database server type: "mysql", "sqlite", "mariadb", "pgsql", "sqlsrv" (see config/database.php)          |
| DB_BACKUP_INTERVAL          | daily              | Automatic database backup interval: "daily", "weekly", etc. **can be set to `never` to disable backups** |
| DB_BACKUP_INTERVAL_ARGS     |                    | Some intervals accept additional constraints (see below)                                                 |
| DB_BACKUP_DUMPER_BINARY_DIR |                    | Allows to define the directory where the `mysqldump` executable is located. Empty, if in PATH variable.  |                                                                                                  
| DB_URL                      |                    | Database connection URL (instead of host and port)                                                       |
| DB_HOST                     | localhost          | Database server host name                                                                                |
| DB_PORT                     | 3306               | Database server port number                                                                              |
| DB_SOCKET                   |                    | Unix domain socket instead of URL, host and port (MySQL and MariaDB only)                                |
| DB_DATABASE                 | HAWKI2             | Database name (please change for your installation!)                                                     |
| DB_USERNAME                 | root               | Username to access the database server                                                                   |
| DB_PASSWORD                 |                    | Password to access the database server                                                                   |
| DB_CHARSET                  | utf8mb4            | Character encoding of the database                                                                       |
| DB_COLLATION                | utf8mb4_unicode_ci | Database collation (MySQL and MariaDB only)                                                              |
| MYSQL_ATTR_SSL_CA           |                    | SSL Certificate Authority file for MySQL SSL connections                                                 |

#### DB_BACKUP_INTERVAL

Under the hood we are using a [PHP class](https://github.com/illuminate/console/blob/master/Scheduling/ManagesFrequencies.php), to manage the frequency. This class supports a wide range of frequencies, which can be set with the `DB_BACKUP_INTERVAL` variable.
Some of them are simple, fixed frequencies like `daily` or `weekly`, while others are more flexible and allow for additional constraints, such as `dailyAt` (which allows you to specify the time of day for the backup) or `weeklyOn` (which allows you to specify the day of the week and time for the backup).
So, to configure them to your needs, you can use this variable to pass along additional parameters as either a single string value, or a single numeric value (e.g. "20:00" or "20")
Or an JSON array to pass multiple values (e.g. ["sunday", "12:31"] or ["20:00", "wednesday", "15:00"])

> Example:
> - DB_BACKUP_INTERVAL="cron", DB_BACKUP_INTERVAL_ARGS="0 0 * * *" for daily backup at midnight
> - DB_BACKUP_INTERVAL="dailyAt", DB_BACKUP_INTERVAL_ARGS="20:00" for daily backup at 8pm
> - DB_BACKUP_INTERVAL="daysOfMonth", DB_BACKUP_INTERVAL_ARGS="[1, 13, 28]" for backup on the 1st, 13th and 28th of each month, etc.

## HAWKI Profile Configuration

Configuration for the HAWKI AI assistant profile and system user.

> **Note:** These migration attributes cannot be changed after running the database migration. If you want to change the HAWKI_AVATAR, place the file in `/public/img` folder and update the name here before migration.

| Variable       | Default Value   | Description                                                |
|----------------|-----------------|------------------------------------------------------------|
| HAWKI_NAME     | HAWKI           | Display name for the HAWKI AI assistant                    |
| HAWKI_USERNAME | HAWKI           | Username for the HAWKI AI assistant                        |
| HAWKI_AVATAR   | hawkiAvatar.jpg | Avatar image filename (must be in `/public/img` directory) |

## AI Connection

Configuration for AI provider API keys and endpoints. Add your AI provider API keys here to enable AI functionality.

> **Note:** For complete provider configuration and advanced model settings, refer to the HAWKI Documentation and the `config/model_providers.php` file.

| Variable            | Default Value | Description                                           |
|---------------------|---------------|-------------------------------------------------------|
| OPENAI_API_KEY      |               | OpenAI API key for accessing GPT models               |
| GWDG_API_KEY        |               | GWDG API key for accessing academic cloud AI services |
| GOOGLE_API_KEY      |               | Google AI API key for accessing Gemini models         |
| OPEN_WEB_UI_API_KEY |               | OpenWebUI API key for local AI model access           |

## File Converter Configuration

Configuration for document conversion services. Choose between HAWIK's built-in converter or GWDG's Docling service.

> **Note:** To use GWDG Docling converter, you'll need a valid GWDG_API_KEY.

| Variable                     | Default Value                                         | Description                                           |
|------------------------------|-------------------------------------------------------|-------------------------------------------------------|
| FILE_CONVERTER               | hawki_converter                                       | Converter to use: "hawki_converter" or "gwdg_docling" |
| HAWKI_FILE_CONVERTER_API_URL | http://file-converter                                 | Base URL of the hosted HAWKI converter service (a legacy value ending in `/extract` is still accepted) |
| HAWKI_FILE_CONVERTER_API_KEY | 123456                                                | API key for the HAWKI converter service               |
| GWDG_FILE_CONVERTER_API_URL  | https://chat-ai.academiccloud.de/v1/documents/convert | URL to the GWDG Docling converter service             |

### Pre-processing Binaries

Before passing an uploaded file to the configured converter service, HAWKI can locally pre-process certain image formats that the converter might not support natively. This is done by calling external CLI tools that must be installed on the server:

- **rsvg-convert** (package `librsvg2-bin`) – converts SVG files to PNG so they can be forwarded to the converter.
- **ImageMagick** `convert` (package `imagemagick`) – converts multi-page or exotic raster formats (TIFF, PSD, EPS, AI, BMP, ICO, …) to JPEG, one file per page.

Both tools are pre-installed in the official HAWKI Docker image. For bare-metal or custom installations, install them via your package manager (e.g. `apt-get install librsvg2-bin imagemagick`) and optionally override the binary paths below if they are not on the system `PATH`.

| Variable                           | Default Value | Description                                                                                                                                                                                   |
|------------------------------------|---------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| FILE_CONVERTER_BINARY_RSVG_CONVERT | rsvg-convert  | Path or name of the `rsvg-convert` binary. Override if it is not on the system PATH (e.g. `/usr/bin/rsvg-convert`).                                                                           |
| FILE_CONVERTER_BINARY_IMAGE_MAGICK | convert       | Path or name of the ImageMagick `convert` binary. Override if it is not on the system PATH (e.g. `/usr/bin/convert`). On newer ImageMagick 7 installs the binary may also be called `magick`. |

## Web Search

Backend of the built-in web search tool, which models without native web search use. Searches go to an external provider, so an outage, rate limit or expired key at that provider disables web search for every user. Configuring the other provider as a fallback is recommended: when the default provider fails, the same search is sent to the fallback provider. A search that succeeds without results is not retried. Each fallback is logged as a warning with the provider names and HTTP status, never with the search query.

| Variable                      | Default Value                                   | Description                                                                                      |
|-------------------------------|-------------------------------------------------|--------------------------------------------------------------------------------------------------|
| WEB_SEARCH_PROVIDER           |                                                 | Default provider: "brave", "tavily", "staan", "parallel" or "searxng". Empty = the tool returns an error when a model calls it |
| WEB_SEARCH_FALLBACK_PROVIDER  |                                                 | Provider used when the default fails: "brave", "tavily", "staan", "parallel" or "searxng". Empty = no fallback |
| BRAVE_SEARCH_API_KEY          |                                                 | Brave Search API subscription token                                                              |
| BRAVE_SEARCH_API_URL          | https://api.search.brave.com/res/v1/web/search  | Brave Search API endpoint                                                                        |
| TAVILY_SEARCH_API_KEY         |                                                 | Tavily API key                                                                                   |
| TAVILY_SEARCH_API_URL         | https://api.tavily.com/search                   | Tavily Search API endpoint                                                                       |
| STAAN_SEARCH_API_KEY          |                                                 | Staan API key                                                                                    |
| STAAN_SEARCH_API_URL          | https://api.staan.ai/v2/search/web              | Staan Web Search API endpoint                                                                    |
| STAAN_SEARCH_MARKET           | de-de                                           | Staan search market: "de-de", "en-us" or "fr-fr"                                                 |
| STAAN_SEARCH_EXTRA_SNIPPETS   | true                                            | true = Staan fetches each result page and returns its passages most relevant to the query ("Web Search for AI"; slower, billed separately). false = short search-result snippets only |
| PARALLEL_SEARCH_API_KEY       |                                                 | Parallel API key; the same key is valid for the EU endpoint                                       |
| PARALLEL_SEARCH_API_URL       | https://eu.parallel.ai/v1/search                | Parallel Search API endpoint. The EU endpoint processes the search in the EU; the global endpoint (api.parallel.ai) in the USA |
| PARALLEL_SEARCH_MODE          | fast                                            | Search mode: "fast", "basic" or "turbo" (English and Japanese queries only). "advanced" is not available on the EU endpoint and is rejected by HAWKI |
| PARALLEL_SEARCH_LOCATION      |                                                 | Optional ISO 3166-1 country code for geo-targeted results, e.g. "de". Empty = the parameter is not sent      |
| PARALLEL_SEARCH_MAX_CHARS_TOTAL | 8000                                          | Upper bound for the excerpt characters of one search across all results. Do not set it below about 1,500        |
| SEARXNG_SEARCH_API_URL        |                                                 | Search endpoint of a self-hosted SearXNG instance, e.g. https://searx.example.org/search          |

Example with Tavily as default and Brave as fallback:

```dotenv
WEB_SEARCH_PROVIDER=tavily
WEB_SEARCH_FALLBACK_PROVIDER=brave
TAVILY_SEARCH_API_KEY=your-tavily-key
BRAVE_SEARCH_API_KEY=your-brave-key
```

### Self-hosted search with SearXNG

[SearXNG](https://github.com/searxng/searxng) is an open-source metasearch engine that you host yourself. It needs no API key or contract: your instance forwards each search to the upstream engines it has enabled (e.g. DuckDuckGo, Bing, Wikipedia), so those engines see the queries coming from your server, but no search API provider receives them with your account. The instance needs two adjustments:

- **Enable the JSON format** in `settings.yml`. It is disabled by default, and HAWKI's requests are refused with HTTP 403 without it:
  ```yaml
  search:
    formats:
      - html
      - json
  ```
- **Allow HAWKI past the bot limiter**, if `server.limiter` is enabled. The limiter treats requests from servers as bots and allows only a few API requests per IP and hour. Add the HAWKI server's IP to `pass_ip` in the instance's `limiter.toml`:
  ```toml
  [botdetection.ip_lists]
  pass_ip = ["192.0.2.10"]  # the HAWKI server
  ```

Result quality depends on which upstream engines the instance has enabled and whether they block the instance; combining SearXNG with a commercial provider as fallback covers both cases:

```dotenv
WEB_SEARCH_PROVIDER=searxng
WEB_SEARCH_FALLBACK_PROVIDER=brave
SEARXNG_SEARCH_API_URL=https://searx.example.org/search
BRAVE_SEARCH_API_KEY=your-brave-key
```

### Parallel (EU endpoint)

The `parallel` provider calls Parallel's Search API on its **EU endpoint** (`https://eu.parallel.ai/v1/search`) instead of the global one: the query, objective, results and excerpts are processed in the EU and not retained by Parallel, and no result page is fetched live. Parallel is still a US company; billing, usage and connection data without search content are processed in the USA. Parallel's Customer Terms require a signed data processing agreement when personal data is processed, so check this before using the provider for chats that may contain personal data.

- Keep `PARALLEL_SEARCH_API_URL` on `eu.parallel.ai`. Pointing it at `https://api.parallel.ai/v1/search` sends the queries to the USA.
- `PARALLEL_SEARCH_MODE` must be `fast`, `basic` or `turbo`. Parallel's default mode `advanced` is not available on the EU endpoint (HTTP 422), so HAWKI rejects it with a configuration error instead of sending the request.
- Freshly created API keys are activated for the EU endpoint after about one hour; run a search before relying on the provider.
- An EU pair is Staan as default provider with Parallel as fallback. Approve both providers for the same kind of queries before enabling the fallback.

```dotenv
WEB_SEARCH_PROVIDER=staan
WEB_SEARCH_FALLBACK_PROVIDER=parallel
STAAN_SEARCH_API_KEY=your-staan-key
PARALLEL_SEARCH_API_KEY=your-parallel-key
```

## Filesystem Storage

Uploaded media files are stored on a configurable storage disk and are always served through the HAWKI storage proxy, which checks access rights before streaming the content. The storage disks for attachments and avatars are selected independently; local disk, Amazon S3, Nextcloud, or SFTP can be used.

| Variable                  | Default Value      | Description                                                        |
|---------------------------|--------------------|--------------------------------------------------------------------|
| FILESYSTEM_DISK           | local              | Framework fallback disk — unused by HAWKI code; storage is resolved via STORAGE_DISK / AVATAR_STORAGE. Resolving it logs a runtime warning. Keep "local". |
| STORAGE_DISK              | local_file_storage | Storage disk for file attachments                                  |
| AVATAR_STORAGE            | public             | Storage disk for user avatars                                      |
| REMOVE_FILES_AFTER_MONTHS | 6                  | Automatic file cleanup after X months                              |

### S3 Configuration

| Variable          | Default Value | Description            |
|-------------------|---------------|------------------------|
| S3_ACCESS_KEY     |               | S3 access key          |
| S3_SECRET_KEY     |               | S3 secret key          |
| S3_REGION         |               | S3 region              |
| S3_ENDPOINT       |               | S3 endpoint URL        |
| S3_DEFAULT_BUCKET |               | Default S3 bucket name |

### Nextcloud Configuration

| Variable            | Default Value | Description                                |
|---------------------|---------------|--------------------------------------------|
| NEXTCLOUD_BASE_URL  |               | Base URL of your Nextcloud instance        |
| NEXTCLOUD_BASE_PATH |               | Base path within Nextcloud for HAWKI files |
| NEXTCLOUD_USERNAME  |               | Nextcloud username                         |
| NEXTCLOUD_PASSWORD  |               | Nextcloud password or app token            |

### SFTP Configuration

| Variable       | Default Value | Description              |
|----------------|---------------|--------------------------|
| SFTP_HOST      |               | SFTP server hostname     |
| SFTP_PORT      | 22            | SFTP server port         |
| SFTP_USERNAME  |               | SFTP username            |
| SFTP_PASSWORD  |               | SFTP password            |
| SFTP_BASE_PATH |               | Base path on SFTP server |

## File Upload Settings

The following settings define the limits and allowed types for file uploads in HAWKI. These settings are crucial for ensuring that the application can handle file uploads securely and efficiently, while also providing a good user experience.

> IMPORTANT! Your upload limits must be supported by your PHP configuration (e.g. `post_max_size` and `upload_max_filesize` in php.ini). If you set a file size limit that exceeds your PHP configuration, the limits will automatically be reduced to the maximum allowed by PHP, which may lead to confusion if you are not aware of this behavior. Always ensure that your PHP configuration supports the file size limits you set in these environment variables.

:::tip Docker Users

If you are using our Docker image: Use the `MAX_UPLOAD_SIZE` variable in the Docker configuration to set the PHP and Nginx limits accordingly.

:::

| Variable                  | Default Value | Description                                                                                                                                                                     |
|---------------------------|---------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| MAX_FILE_SIZE             | 10485760      | The maximum file size for an uploaded file (e.g., attachment) in bytes. The default is 10 MB (10 * 1024 * 1024 bytes). The effective limit is additionally capped by the PHP `upload_max_filesize` / `post_max_size` settings (see `MAX_UPLOAD_SIZE` above for the Docker image). |
| MAX_AVATAR_FILE_SIZE      | 2097152       | The maximum file size for an avatar in bytes. The default is 2 MB (2 * 1024 * 1024 bytes).                                                                                      |
| ALLOWED_FILE_MIME_TYPES   |               | A comma-separated list of allowed MIME types for uploaded files (e.g., "image/jpeg,image/png,application/pdf"). If empty, the defaults are defined in the file storage service. |
| ALLOWED_AVATAR_MIME_TYPES |               | A comma-separated list of allowed MIME types for uploaded avatars (e.g., "image/jpeg,image/png"). If empty, the defaults are defined in the avatar storage service.             |
| MAX_ATTACHMENT_FILES      | 0             | The maximum number of files that can be attached to a single message. Set to 0 for unlimited.                                                                                   |

## Session Configuration

These are essential Laravel default variables for session management, and they must be present and active to ensure proper session handling within the application.

| Variable                | Default Value | Description                                                                                                                                                                                           |
|-------------------------|---------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| SESSION_DRIVER          | database      | Specifies the session "driver" or handler used to store session data. Common choices include "file", "cookie", "database", etc. Typically, "database" is used if sessions are stored in the database. |
| SESSION_LIFETIME        | 120           | The session lifetime in minutes. It determines how long a session remains active before it expires.                                                                                                   |
| SESSION_ENCRYPT         | false         | Indicates whether session data should be encrypted. Accepts "true" or "false". When set to "true", it adds an extra layer of security by encrypting session data.                                     |
| SESSION_PATH            | /             | Defines the path for which the session cookie is available. The default value is "/".                                                                                                                 |
| SESSION_DOMAIN          | null          | Specifies the domain that the session cookie is available to. Use "null" to default to the current domain.                                                                                            |
| SESSION_EXPIRE_ON_CLOSE | true          | Defines whether the session should expire when the browser is closed. Set to "true" to expire sessions on browser close, enhancing session security.                                                  |

## Event Broadcasting

Laravel contains an internal mechanism to broadcast events amongst servers. Normally you shouldn't need to change the settings here. Just use the values below and only change them if you really know what you are doing.

| Variable             | Description                      |
|----------------------|----------------------------------|
| BROADCAST_CONNECTION | Broadcasting mechanism: "reverb" |
| BROADCAST_DRIVER     | Broadcasting mechanism: "reverb" |

For websocket connectivity Laravel provides a special server called Reverb. This must be set up for HAWKI since many features rely on real-time communication via web sockets.

| Variable                    | Default Value         | Description                                                                 |
|-----------------------------|-----------------------|-----------------------------------------------------------------------------|
| REVERB_HOST                 | 127.0.0.1 / hawki.com | Hostname of the Reverb server (set to your top-level domain for production) |
| REVERB_PORT                 | 8080 / 443            | Port number of the Reverb server (set to 443 for production)                |
| REVERB_SERVER_HOST          | 0.0.0.0               | Hostname of the Reverb server (set to 0.0.0.0 for production)               |
| REVERB_SERVER_PORT          | 8080                  | Port number of the Reverb server (set to 8080 for production)               |
| REVERB_SCHEME               | http/https            | Connection protocol for the Reverb server: "http" or "https"                |
| REVERB_APP_ID               | hawki                 | Reverb application Id, can be anything you like?                            |
| REVERB_APP_SECRET           | 123456789             | Password to access the Reverb server???                                     |
| REVERB_APP_KEY              | 123456789             | Secret key to access the Reverb server ???                                  |
| REVERB_APP_PING_INTERVAL    | 60                    | Ping interval in seconds ???                                                |
| REVERB_APP_MAX_MESSAGE_SIZE | 10000                 | Maximum message size in bytes ???                                           |
| REVERB_SCALING_ENABLED      | false                 | "true" or "false"                                                           |
| REVERB_SCALING_CHANNEL      | reverb                | "reverb"                                                                    |

## SSL Certificate Configuration

These environment variables are used to specify the SSL certificate and the corresponding private key that are essential for establishing secure TLS/SSL connections in certain broadcasting setups. This is particularly crucial when using Reverb or similar services with encrypted connections, ensuring data is securely transmitted over HTTPS.

| Variable            | Description                                                                                                                                                                         |
|---------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| SSL_CERTIFICATE     | Specifies the path to your SSL certificate file. This certificate is used to authenticate and establish a secure connection between the server and the client.                      |
| SSL_CERTIFICATE_KEY | Specifies the path to the private key file corresponding to your SSL certificate. The key is required to confirm the identity of the server and encrypt the data being transmitted. |

In the broadcasting configuration, these variables are used to configure the Guzzle HTTP client with appropriate SSL settings. By providing these files, you enable SSL/TLS encryption for broadcast services, enhancing the security of data in transit.

## Queue Worker Configuration

This configuration setting is used to specify the queue connection that should be used by the Laravel application. This is essential for managing asynchronous tasks such as sending emails, processing uploads, or any other task that can be handled in the background.
| Variable| Description|
|---|---|
| QUEUE_CONNECTION| Defines the queue connection that the Laravel application will use. Options include "sync", "database", "redis", etc. The "database" connection is typically used to store jobs in a database table, which is useful for tracking, retrying, or monitoring queued jobs effectively.|

## Authentication and Authorization

Access to HAWKI is restricted for registered users. In a production environment, you usually want to connect to your LDAP directory, OpenID provider, or Shibboleth service to make HAWKI available to your staff and/or students. For simpler setups (e.g., a small project setup for a single course), you can use the built-in Test User Authentication mechanism. This allows defining a small set of pre-allocated users in the local database (set up in advance by you).

> ***NOTE:*** If you want a small setup with fixed users but want to allow the users to change their passwords, you can install LDAP (https://github.com/lldap/lldap) on the same machine as HAWKI.

Supported authentication methods:

- LDAP
- OIDC (OpenID Connect)
- Shibboleth

Set the AUTHENTICATION_METHOD variable to one of the following:

```
    AUTHENTICATION_METHOD="LDAP"
    AUTHENTICATION_METHOD="OIDC"
    AUTHENTICATION_METHOD="Shibboleth"
```

According to your authentication method, set the necessary variables as follows:

> Custom authentication methods can be implemented as described in
> the [Custom Auth Services documentation](../500-Backend/200-Authentication/100-Custom-Auth-Providers.md).
> To register your own class: `AUTHENTICATION_METHOD="App\Services\Auth\MyCustomAuthService"`

## LDAP, OIDC and Shibboleth Configuration

The environment variables for configuring the authentication providers are described in
the [Authentication deployment documentation](../200-Configuration/400-Authentication.md).

## External Communication Configuration

These settings control API access to HAWKI models and user token creation capabilities.

| Variable                     | Default Value | Description                                                                                                                                                                                                                                |
|------------------------------|---------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| ALLOW_EXTERNAL_COMMUNICATION | false         | Master switch for external API access. When "true", API requests through external endpoints are permitted. When "false", all external API requests are blocked.                                                                            |
| ALLOW_USER_TOKEN_CREATION    | false         | Controls whether users can create their own API tokens via the web interface. When "true", users can create, view, and revoke tokens through the profile page. When "false", only administrators can create tokens via command line tools. |

> **Security Note:** Both settings must be considered for managing API access:
>- `ALLOW_EXTERNAL_COMMUNICATION=true` and `ALLOW_USER_TOKEN_CREATION=true`: Users can create tokens and use the API
>- `ALLOW_EXTERNAL_COMMUNICATION=true` and `ALLOW_USER_TOKEN_CREATION=false`: Only admin-created tokens can use the API
>- `ALLOW_EXTERNAL_COMMUNICATION=false`: No API access regardless of token creation setting

## Caching

The following settings allow use a dedicated cache server to speed up some often executed code paths like database queries and so on. Usually a very fast storage like Memcached or Redis is used for this. By default, the local database will be used, which should be fine for most installations. So only change these values if you really need to.

| Variable     | Default Value | Description                                                                                                        |
|--------------|---------------|--------------------------------------------------------------------------------------------------------------------|
| CACHE_STORE  | database      | Cache storage type: "array", "database", "file", "memcached", "redis", "dynamodb", "octane" (see config/cache.php) |
| CACHE_PREFIX |               | Prefix for cache keys (by default calculated from the app name)                                                    |

### Database Cache Configuration

| Variable                 | Default Value | Description                           |
|--------------------------|---------------|---------------------------------------|
| DB_CACHE_TABLE           | cache         | Database table name for cache storage |
| DB_CACHE_CONNECTION      |               | Database connection for cache         |
| DB_CACHE_LOCK_CONNECTION |               | Database connection for cache locks   |

### Memcached Configuration

| Variable                | Default Value | Description                            |
|-------------------------|---------------|----------------------------------------|
| MEMCACHED_HOST          | 127.0.0.1     | Memcached server hostname              |
| MEMCACHED_PORT          | 11211         | Memcached server port                  |
| MEMCACHED_USERNAME      |               | Memcached username (if required)       |
| MEMCACHED_PASSWORD      |               | Memcached password (if required)       |
| MEMCACHED_PERSISTENT_ID |               | Persistent connection ID for Memcached |

### Redis Cache Configuration

| Variable                    | Default Value | Description                      |
|-----------------------------|---------------|----------------------------------|
| REDIS_CACHE_CONNECTION      | cache         | Redis connection name for cache  |
| REDIS_CACHE_LOCK_CONNECTION | default       | Redis connection for cache locks |

### DynamoDB Configuration

| Variable             | Default Value | Description                   |
|----------------------|---------------|-------------------------------|
| DYNAMODB_CACHE_TABLE | cache         | DynamoDB table name for cache |
| DYNAMODB_ENDPOINT    |               | DynamoDB endpoint URL         |

## Redis Server

Redis configuration is used for Reverb scaling (when `REVERB_SCALING_ENABLED=true`), caching, and optionally as a session store. Redis provides high-performance data storage for real-time features.

| Variable       | Default Value | Description                                                 |
|----------------|---------------|-------------------------------------------------------------|
| REDIS_CLIENT   | phpredis      | PHP library used to access Redis: "phpredis" or "predis"    |
| REDIS_HOST     | localhost     | Redis server hostname                                       |
| REDIS_PORT     | 6379          | Redis server port number                                    |
| REDIS_USERNAME |               | Redis username (Redis 6.0+)                                 |
| REDIS_PASSWORD |               | Redis server password                                       |
| REDIS_DB       | 0             | Redis database number for normal data                       |
| REDIS_CACHE_DB | 1             | Redis database number for cache data                        |
| REDIS_CLUSTER  | redis         | Redis cluster configuration                                 |
| REDIS_PREFIX   |               | Prefix for Redis keys (by default calculated from app name) |

## Email Configuration

The email configuration settings allow the application to send invitation emails to users, enabling them to invite other users to group chats. This feature is currently in beta testing. Ensure that the mail server settings are correctly configured to enable email functionality.

> **Note:** For development and testing, you can use `MAIL_MAILER=log` to log emails instead of sending them.

| Variable          | Default Value | Description                                                                                            |
|-------------------|---------------|--------------------------------------------------------------------------------------------------------|
| MAIL_MAILER       | smtp          | The mailer method to use for sending emails. Options: "smtp", "log", "array", "sendmail"               |
| MAIL_HOST         |               | The hostname of the SMTP server used to send emails                                                    |
| MAIL_PORT         | 587           | The port number used by the SMTP server. Use 465 for SSL or 587 for TLS                                |
| MAIL_USERNAME     |               | The username for authenticating with the SMTP server                                                   |
| MAIL_PASSWORD     |               | The password for authenticating with the SMTP server                                                   |
| MAIL_ENCRYPTION   | tls           | The encryption method used to secure email transmissions. Use 'ssl' for port 465 or 'tls' for port 587 |
| MAIL_FROM_ADDRESS |               | The email address that will appear as the sender of the invitation emails                              |
| MAIL_FROM_NAME    | HAWKI         | The display name that will appear as the sender of the invitation emails                               |

## Encryption Configuration

For enhanced security, HAWKI utilizes individual salts for each component to ensure that data is encrypted uniquely. While not mandatory, using unique hash keys for each component is recommended to maximize the security of user data, invitations, AI components, passkeys, and backups.

> **Security Note:** All salt values should be base64-encoded random strings. Generate new salts for each installation to ensure maximum security.

| Variable                 | Default Format                 | Description                                                                                        |
|--------------------------|--------------------------------|----------------------------------------------------------------------------------------------------|
| USERDATA_ENCRYPTION_SALT | base64:someRandomSalt==        | The salt used specifically for encrypting user data                                                |
| INVITATION_SALT          | base64:someOtherRandomSalt==   | The salt used for encrypting invitations data                                                      |
| AI_CRYPTO_SALT           | base64:someVeryCoolSalt==      | Used to generate a derived key for the AI messages in the group chat                               |
| PASSKEY_SALT             | base64:somePrettyAwesomeSalt== | The salt used for encrypting passkey data, contributing to robust password and credential security |
| BACKUP_SALT              | base64:someLegendarySalt==     | The salt used to encrypt backup data, ensuring their security during storage and transfer          |

## Links

| Variable         | Description                                |
|------------------|--------------------------------------------|
| IMPRINT_LOCATION | The URL to your organization imprint page. |
