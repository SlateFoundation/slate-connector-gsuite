# Slate GSuite Connector

Provides for data synchronization between a Slate site and a Google Workspace / G Suite domain

## Authentication

This module uses **Domain-Wide Delegation** so that an administrator can connect Slate with Google once upfront and enable Slate to carry out actions as any user in the domain without individuals needing to manually link their Google accounts.

## Features

- Push Users
    - Create Google accounts for Slate users
    - Discover existing Google accounts and match them to Slate users
    - Leave out people who cannot log in to Slate, those with the account level Disabled or Contact: no Google account is created, changed or mapped for them
    - Keep one mapping per person: a mapping to a Google account that no longer exists is replaced once another account is found or created. If a person is mapped to several existing accounts, all are kept and the job log has a warning
- Create Calender Events
    - [Create Section Event](http://forum.slate.is/t/gsuite-section-calendar-events/206) link added to section homepages automates creating a Google Calendar event with all students and teachers for the section added as guests and a Google Meet link attached
- Sign Out Locked Accounts
    - When an administrator [locks an account](https://github.com/SlateFoundation/slate/blob/develop/specs/behaviors/account-lock.md) in Slate, the person is signed out of their Google account on every device. It uses the `admin.directory.user.security` scope from the setup below
    - The result is shown to the administrator. A failure does not undo the lock
    - Signing out ends web and device sessions. It does not change the Google password or remove other apps' access to the account, so do both in the Google Admin console if someone else may know the password. With [password push](#password-push) turned on, the password is replaced too
- Push Passwords (off by default)
    - When someone sets a new password in Slate, their Google account gets the same one. See [Password Push](#password-push)

## Setup

1. Follow the first two sections of the Google guide to [Perform Google Workspace Domain-Wide Delegation of Authority](https://developers.google.com/admin-sdk/directory/v1/guides/delegation)
    - [Create the service account and credentials](https://developers.google.com/admin-sdk/directory/v1/guides/delegation#create_the_service_account_and_credentials)
        - Create a new project if you don't have one anyway. The name doesn't matter, you can use the school's name.
        - When creating a key, choose the **JSON** format as the guide recommends
    - [Delegate domain-wide authority to your service account](https://developers.google.com/admin-sdk/directory/v1/guides/delegation#delegate_domain-wide_authority_to_your_service_account)
        - When delegating domain-wide authority to the service account, paste the following list of **OAuth Scopes**:

            ```
            https://www.googleapis.com/auth/admin.directory.user,https://www.googleapis.com/auth/admin.directory.user.security,https://www.googleapis.com/auth/calendar
            ```

    - Ignore the *Instantiate an Admin SDK Directory service object* section

2. Open the downloaded **JSON** file from creating the key, and populate the `API::$clientId`, `API::$clientEmail`, and `API::$privateKey` settings in `php-config/Slate/Connectors/GSuite/API.config.d/credentials.php`
    - Configure `API::$domain` with the primary domain name associated with the Google Workspace
    - Configure `API::$adminUser` with the email address of an admin user Slate can act as when making changes in the Google Workspace

3. Enable the following APIs within the project created at the beginning of step 1:
    - [Admin SDK API](https://console.cloud.google.com/apis/library/admin.googleapis.com)
    - [Google Calendar API](https://console.cloud.google.com/apis/library/calendar-json.googleapis.com)

4. If Slate's original Google Apps connector has been in use, be sure to execute the `Slate/Connectors/GSUite/20210427_connector-mappings.php` migration before using the connector

## Usage

### Connector

Access the connector at <https://myschool.example.org/connectors/gsuite>

### Password Push

While this is on:

- **A new password in Slate** is set on the person's Google account too, once Slate has saved it. This covers every way of setting one, including temporary passwords and imports
- **Locking an account** in Slate gives the Google account a random password that nobody sees. The person's next new password in Slate replaces it. Lifting a lock without a code does not set a password, so the person must then set a new one to use Google again
- **A password set while the account is locked** is not sent to Google

To turn it on:

1. Run **Push Users** from the connector first, in pretend mode and then for real. It maps people to their Google accounts, and only mapped accounts get passwords. Check the matches, now and each time you run it: whoever is mapped to a Google account can set its password from Slate, and people are also matched by an email address they can change themselves
2. Create `php-config/Slate/Connectors/GSuite/Connector.config.d/passwords.php`:

    ```php
    <?php

    Slate\Connectors\GSuite\Connector::$pushPasswords = true;
    ```

3. Tell people about the new password rule. While this is on, Slate refuses a new password that Google would refuse, and says why. It must have 8 to 100 ASCII characters, with no space at the start or the end. Passwords people have now keep working in Slate. This needs a Slate version that has `Slate\People\PasswordRequirements`; an older one accepts any password, and those that Google does not take are not sent

To turn it off, remove the file or set the value to `false`. Google accounts keep the passwords they have, so a person who is locked at that time keeps the random one until it is reset in Google.

Turning it on changes no password by itself. A Google account gets the Slate password the next time one is set.

What to know before turning it on:

- **Google failures never affect Slate.** The push runs after the response has been sent, so the person sees no warning. The site log has a line with the person's ID and Google's reason, and never the password. The push is not tried again; the person has to set a new password in Slate once more
- **Google can still refuse a password that Slate accepted.** Slate cannot check Google's list of weak passwords, a longer minimum length or a ban on reuse set in the Google Admin console, or Google's record of old passwords. In that case the new password works in Slate and the Google account keeps its old one. If your domain asks for more than 8 characters, set `Emergence\People\User::$minPasswordLength` to the same number
- **The password rule is for everyone on the site**, also people without a Google account
- **Administrators are not treated differently.** Google lets only a super administrator change another administrator's password, so it depends on the role of `API::$adminUser`. If that is a super administrator, the Slate password of a mapped Google administrator opens Google as well
- **Slate administrators gain reach.** Whoever can set a person's password in Slate can set it on that person's Google account
- **Google may keep existing sessions.** The API does not promise that a new password ends them. Only locking also signs the person out
- **Mapping is required by default.** `Connector::$pushPasswordsByEmail = true` also finds unmapped accounts by the person's email address at the domain. Use it only if people cannot change their own email address in Slate, which they can by default. Otherwise anyone could enter a colleague's address and set the password of that Google account
- **`User::$onPasswordSet` is used.** The connector keeps a callable that is already there and calls it first. A site that assigns its own later, such as in `php-config/Emergence/People/User.config.php`, must call the earlier one or nothing is pushed

### Calendar Event Creator

Access the **Create Section Event** button from the sidebar on any section's homepage.

## Tests

`tests/password-push.php` runs the password push and the lock handlers against a fake Google and a fake database, and `tests/push-users.php` does so for whom Push Users covers and the mappings it keeps. They need only PHP 8.2 or later with curl:

```bash
docker run --rm -v "$PWD:/c:ro" php:8.3-cli php /c/tests/password-push.php
docker run --rm -v "$PWD:/c:ro" php:8.3-cli php /c/tests/push-users.php
```

Set `SLATE_USER_CLASS` to the path of Slate's `php-classes/Emergence/People/User.php` to run the first with that class, and Slate's password requirements, in place of the test's own copies.
