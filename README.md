# Configuration management

Configuration and management of a Datahub/Imagehub/Arthub installation via Ansible.

## Per-server settings

Select applications through inventory groups. Override the following settings
in `host_vars` where needed.

| Setting | Default | Effect |
| --- | --- | --- |
| `cron_enabled` | `true` | Schedule the daily import and any additional nightly root job. |
| `cron_import_hour`, `cron_import_minute` | `'20'`, `'0'` | Start the Datahub import at this server-local time. |
| `imagehub.meemoo_manifests_enabled` | unset | Set to `false` to skip the extra meemoo manifest command. The service URL must still be configured to enable it. |
| `nginx_daily_reload` | `false` | Check nginx and reload it daily at 05:00 server time. |
| `datahub.extra_scripts` | unset | Install a directory of PHP scripts listed in `roles/datahub/files/<name>/scripts.yml`. |

Configure certificates in each application's `nginx.ssl`. By default the pipeline
deploys and schedules one `datahub.ini`. Use `harvests` for several EDB imports
or `ini_configs` for custom templates with their own scheduling (such as KMSKA).

Set `datahub_pipeline.eiz.url` explicitly in each environment's inventory.
Both single and named harvests require it. Before updating an inventory that
relied on the old production default, add the correct URL to its `host_vars`
or inventory-specific `group_vars`. Custom `ini_configs` use their own endpoints.

```yaml
datahub_pipeline:
  eiz:
    url: https://adapter.example.org/oai
```

Keep SQLite sources and museum-specific OAI prefixes in the inventory as
well. The exporter uses `datahub.nginx.server_name` over HTTPS by default.
Set `datahub_pipeline.datahub_url` only to override that destination.

For an EDB adapter with a self-signed certificate, install its public certificate
manually at `/etc/ssl/datahub-edb.crt` on each pipeline host. Keep the private key
on the adapter. Set `datahub_pipeline.eiz.local_certificate: true` to use that
file in every scheduled EDB harvest. Ansible leaves the file untouched.

### EDB adapter access

The adapter checks HTTP Basic Auth on each HTTPS request, including requests
from localhost. Set `museumplus_oai_adapter.nginx.redirect_to_https: true`
and leave the shared Nginx `auth_basic` setting empty. Configure a separate
account for each Datahub in each environment. In
[`museumplus_oai_adapter.oai.users`](roles/museumplus-oai-adapter/examples/host-vars-additions.yml),
store the bcrypt hash and a list of permitted sets for each username.
Use the matching username and password in `datahub_pipeline.eiz` on that hub.
Keep the password in Ansible Vault. Use a random hexadecimal password that fits
in 72 bytes. The role writes the EIZ INIs with mode `0600` by default.

Update the pipeline clients first, then the adapter between harvests. Move
all clients off HTTP first. The MuseumPlus upstream login stays unchanged.

### Selective EDB publication checks

Omit `datahub_pipeline.publication_check` to leave the job disabled. Set it
to `report` for the first rollout. Only `execute` adds the Datahub command's
`--execute` option. Deploy the updated Datahub and adapter before enabling it.
The check runs once after all successful harvests of the final pass.

Keep each museum's `edb` settings in its `institutions` entry alongside its
name, shorthand and fix. Copy the full list into the inventory, including
institutions outside EDB. Ansible replaces the list even with dictionary
merging enabled. Only entries with `edb` participate in publication checks.
The following example shows one entry for a central harvest.

```yaml
datahub_pipeline:
  publication_check: report
  institutions:
    - name: Mu.ZEE, Kunstmuseum aan zee
      shorthand: MUZEE
      fix_file_path: muzee_oai_adlib.fix
      edb:
        set: muzee
        id_prefix: 'oai:datahub.vlaamsekunstcollectie.be:muzee.be:'
```

The institution name selects the local MongoDB institution set. The prefix
must match the preferred LIDO identifier emitted by the selected fix. The
publication flag follows the existing harvest set (`eiz.set` or the matching
named harvest). Keep institutions outside EDB, including KMSKA, without `edb`.

| Museum set | VKC prefix | Museum or Hero prefix |
|---|---|---|
| `mskObj` | `oai:datahub.vlaamsekunstcollectie.be:mskgent.be:` | `oai:datahub.mskgent.be:mskgent.be:` |
| `muzee` | `oai:datahub.vlaamsekunstcollectie.be:muzee.be:` | `oai:datahub.muzee.be:muzee.be:` |
| `musea_brugge` | `oai:datahub.vlaamsekunstcollectie.be:www.museabrugge.be:` | `oai:datahub.museabrugge.be:www.museabrugge.be:` |

The role renders `publication-check.json` in the pipeline directory, mode
`0600`, using the existing adapter credentials and certificate settings.
Keep this file private. The Datahub command reads it via `--config`.

### Nightly Datahub import

Set the start time per server. Allow the museum ImageHubs to finish publishing
before a central import downloads their exports. The adapter has its own schedule.

Merge these optional settings into the existing pipeline configuration. Keys
are file names in `/tmp`. Use an HTTPS URL or an absolute local path as the source.

```yaml
datahub_pipeline:
  sqlite_files:
    import.iconclass_en.sqlite: /home/example/import.iconclass_en.sqlite
  imagehub_sqlite_files:
    import.iiif_manifests.sqlite: /opt/imagehub/public/import.iiif_manifests.sqlite
    import.datahub_record_ids.sqlite: /opt/imagehub/public/import.datahub_record_ids.sqlite
  rerun: true
  output_file: /opt/datahub-pipeline/output.txt
```

The role stages shared `sqlite_files` once before `imagehub_cronjobs` and
`imagehub_sqlite_files` once per pass. Remove the matching manual downloads and
copies from the cron lists. Each file must pass the Catmandu schema and SQLite
integrity checks before replacement.

Before ImageHub runs, a two-pass or named import can recover from a missing or
invalid local ImageHub export. It logs a warning and uses the cron user's valid
copy in `/tmp`, or creates an empty lookup table there if none is usable. This
can temporarily omit links. Downloads, CSV files and Iconclass stay mandatory.
After ImageHub runs, a valid local export is required and replaces the temporary
copy. With `rerun: true`, the second harvest uses it immediately. With named
harvests and `rerun: false`, the next scheduled harvest uses it. No import is
automatically repeated on failure.

Append `|| exit $?` to a custom call to `vocabularies.sh` to stop on failure.

With `rerun: true` and ImageHub, the first pass writes `output-before-imagehub.txt`.
The last pass keeps the configured log for the Datahub log viewer. A failed
harvest stops dependent commands. The dashboard refresh runs at the end.
Deploy the updated pipeline and regenerate the cron script together.
The `cron_schedule` tag alone only changes the crontab entries.

### Several EDB harvests on one Datahub

Add a `harvests` mapping to `datahub_pipeline`. The role generates one INI per
entry and runs the imports in order. All use the same EDB URL, TLS settings
and Datahub exporter. Remove any old manual harvest commands and omit
`ini_configs` on this host.

```yaml
datahub_pipeline:
  eiz:
    url: https://adapter.example.org/oai
    local_certificate: true
    username: example-museums
    password: "{{ vault_example_museums_password }}"
  harvests:
    mskgent:
      set: mskObj
      institution: MSK
      fix_file: datahub.mskgent.be.fix
      sqlite_files:
        import.iiif_manifests.sqlite: https://msk.example.org/manifests.sqlite
    muzee:
      set: muzee
      institution: MUZEE
      condition_path: '_metadata.institution\\.name'
      fix_file: datahub.muzee.be.fix
      sqlite_files:
        import.iiif_manifests.sqlite: https://muzee.example.org/manifests.sqlite
```

The key `mskgent` produces `datahub_mskgent.ini`. Each INI uses one `institution` shorthand from the shared
institution list and a `fix_file` relative to the fixes directory. Set
`condition_path` when the museum's XML differs from the pipeline default.
Each entry's `sqlite_files` are staged immediately before its import, so the two
examples can safely reuse the same target name within the sequential run.

All named harvests share the configured log for each pass. The first harvest
replaces the previous contents and the others append. Each section starts with
the harvest key and server-local start time. If an import fails, the log keeps
the earlier sections and the failed import's output. With the default path,
the Datahub viewer at `/log` reads `/opt/datahub-pipeline/output.txt`.

### KMSKA import

Keep the initial `kmska_import.sh` call in the server's cron configuration.
It imports only KMSKA from TMS so ImageHub can build the manifests.
After successful manifest generation, the ImageHub role runs
`kmska_import.sh --after-imagehub`. It copies the new manifests and transcriptions,
reuses the TMS tables and imports KMSKA again. VKC, the four Anet profiles,
VKC UAT and Hero Solutions run only in this second pass. Compare `kmska.log`
with `kmska-after-imagehub.log` for the two KMSKA imports.
Deploy the pipeline script and its `KMSKA.pm` override together before
regenerating the cron script.

# Considerations

This Ansible setup currently only works on Debian-based controlled machines. At the time of writing, the following distributions are supported:
* Debian >= 10
* Ubuntu >= 20.04

The controlled machine must also have an application user with sudo privileges along with Python installed.

NOTE: for the Arthub, openjdk-11-jre version 11.0.9.1 does not work with solr, so make sure that either version 8 or version 11.0.11 is installed.
On Debian 10, do this by adding the security repos!

For ResourceSpace and the RS_PTIF extensions, it is important to have adequate space in the /tmp folder (at root level) in order to perform image operatations. If not, it is recommended to add the following line to `include/config.php` in your ResourceSpace setup:
```
$tempdir = tmp_dir_location; # tmp_dir_location can be /opt/tmp/ for example (must be chowned to www-data:www-data)
```

The `resourcespace` role uses `/etc/ImageMagick-7/policy.xml` when present,
otherwise `/etc/ImageMagick-6/policy.xml`. It updates individual XML policies
instead of replacing the complete file, preserving other resource limits and
security rules. The role installs `python3-lxml` for `community.general.xml`.

`resourcespace.imagemagick.disk` defaults to `8GiB` for all installations; no
per-museum setting is required. This is the pixel-cache disk limit, separate
from `resourcespace.imagemagick.memory` (also already defaulting to `8GiB`).
The existing memory and temporary-path settings remain managed by Ansible.
The temporary path still defaults to `/tmp/`; this change does not move it.
The role also retains the network-delegate and indirect-file-read restrictions
previously supplied by the policy template.

A locally tested, manually applied fix for preview jobs whose resource was
deleted is documented in [the ResourceSpace role notes](roles/resourcespace/README.md).
It is not deployed automatically by this playbook.

The `resourcespace_setup` role updates RS_PTIF and copies `sRGB2014.icc` and
`ISOcoated_v2.icc` into `resourcespace.rs_ptif.repo_dir` on each run.
New installations use the colour-conversion template; existing configurations
with `# RS_ptif configuration` must be updated manually. The configured RS_PTIF
branch must include CMYK fallback support. For untagged CMYK images, the template
assumes ISO Coated v2.

# Requirements

To use this Ansible playbook for an installation of the Flemish Art Collection's ecosystem, you need to have a controller (could be either a PC or server) with the following packages installed:

* Ansible >= 2.10
* python-bcrypt
* python-passlib
* python-argcomplete (activate this by running the command `activate-global-python-argcomplete` as root user)

Along with the following Ansible collections:

* ansible.posix
* community.mysql
* community.mongodb
* community.general
* geerlingguy.composer
* rvm.ruby

Set the Ansible hash behavior strategy to 'merge' by ensuring the following line is present in `/etc/ansible/ansible.cfg` (assuming your Ansible configuration is in `/etc/ansible`):
```
hash_behaviour = merge
```

On a Debian-based control machine, you can provide all necessary packages and collections listed above by executing the following commands as root:
```
apt update
apt install software-properties-common
apt-add-repository --yes --update ppa:ansible/ansible
apt install ansible
apt install python-bcrypt python-passlib
apt install python-argcomplete
activate-global-python-argcomplete
ansible-galaxy collection install ansible.posix
ansible-galaxy collection install community.mysql
ansible-galaxy collection install community.mongodb
ansible-galaxy collection install community.general
ansible-galaxy install geerlingguy.composer
ansible-galaxy install rvm.ruby
vim /etc/ansible/ansible.cfg
```

# Usage

Before installing the server, it is best to have the appropriate DNS records with the domain name(s) that you plan on hosting on this machine. If the used domain names do not yet exist when executing the play, LetsEncrypt will fail to install its certificates. Note: the certificates are installed at the very end of the run, so everything else will be set up properly, but you will have to run the play again after the DNS records are made in order to setup the necessary SSL certificates.
This does not apply if you use have SSL certificates of your own and do not plan to use LetsEncrypt.

To install the Datahub, make sure you have a Gmail account with 2-factor authentication enabled. You can do this by browsing to https://myaccount.google.com and clicking the security tab. Then set up an app password (Security tab > App passwords), under 'Select app' choose 'Other (Custom name)', enter 'Datahub' and click 'Generate'. Save this password, we will need it to set up the Datahub admin account. We will refer to this password later on with `gmail_app_password` (and your gmail account with `my_name@gmail.com`).

Assuming your Ansible configuration is found in `/etc/ansible` on your control machine, you will need to make a new `hosts` file and a `host_var` folder in a new environment as described below. In this example, we will assume you want to name your environment "vkc", the IP of the controlled machine is "100.100.100.100" and you want to give your machine the alias "vkc-ecosystem".

Folder structure:

```
/etc/ansible/environments
├── vkc
│   ├── hosts
│   └── host_vars
|       └── vkc-ecosystem
```

If you want to install everything (Datahub, Dashboard, Arthub, ResourceSpace, Cantaloupe, Imagehub and Condition reporting tool), then your `hosts` file will look like this:

```
all:
  hosts:
    vkc-ecosystem:
      ansible_host: 100.100.100.100
  children:
    datahub:
      hosts:
        vkc-ecosystem
    datahub_pipeline:
      hosts:
        vkc-ecosystem
    datahub_dashboard:
      hosts:
        vkc-ecosystem
    museumplus_oai_adapter:
      hosts:
        vkc-ecosystem
    arthub:
      hosts:
        vkc-ecosystem
    resourcespace:
      hosts:
        vkc-ecosystem
    cantaloupe:
      hosts:
        vkc-ecosystem
    imagehub:
      hosts:
        vkc-ecosystem
    condition_reports:
      hosts:
        vkc-ecosystem
```

You will need to provide a number of configuration parameters, depending on your setup. If the naming of the applications and systemd services do not matter and you're okay with everything being installed in `/opt` (and ResourceSpace in `/var/www`), then below is the bare minimum that you need to provide in your `host_vars` (in this case, in `/etc/ansible/environments/vkc/host_vars/vkc-ecosystem`. Additional configurable options can be found in `group_vars/all`.

```
letsencrypt_email: ops@example.com
application_user: vkc
application_password: vkc_password
ansible_user: vkc
ansible_password: vkc_password
ansible_sudo_pass: vkc_password
mariadb_root_password: mariadb_root_password
datahub:
  service_organisation: Organization name
  service_organisation_website: https://www.example.com
  service_email: datahub@example.com
  contact_email: info@example.com
  nginx:
    server_name: datahub.example.com
  mongodb:
    root_username: vkc
    root_password: mongodb_root_password
    password: datahub_password
  mailer:
    username: my_name@gmail.com
    password: gmail_app_password
    delivery_address: my_name@gmail.com
  admin:
    username: admin
    password: datahub_admin_password
    first_name: Admin first name
    last_name: Admin last name
    email: datahub_admin@example.com
  consumer:
    password: datahub_consumer_password
    email: datahubconsumer@example.com
datahub_pipeline:
  eiz:
    url: https://museumplus-oai.example.com/oai
    set: vkc
    username: example-vkc
    password: "{{ vault_example_vkc_password }}"
datahub_dashboard:
  service_email: dashboard@example.com
  datahub_url: https://datahub.example.com/oai
  nginx:
    server_name: dashboard.example.com
  mongodb:
    root_username: vkc
    root_password: mongodb_root_password
    password: dashboard_user_password
museumplus_oai_adapter:
  app_secret: museumplus_oai_adapter_app_secret
  museumplus:
    export_url: museumplus_export_url
    username: museumplus_username
    password: museumplus_password
    webpublication_ids: museumplus_webpublication_ids
    org_units: museumplus_org_units
    timeout_seconds: museumplus_timeout_seconds
  oai:
    identifier_prefix: museumplus_oai_identifier_prefix
    default_set_spec: museumplus_default_set_spec
    users:
      example-vkc:
        password_hash: '<bcrypt hash for this hub>'
        sets: [vkc]
  mysql:
    password: museumplus_oai_adapter_mysql_password
  nginx:
    server_name: museumplus-oai.example.com
    redirect_to_https: true
arthub:
  nginx:
    server_name: arthub.example.com
resourcespace:
  base_url: https://resourcespace.example.com
  admin:
    full_name: ResourceSpace Admin
    email: rs_admin@example.com
    username: admin
    password: resourcespace_admin_password
    from_email: resourcespace@example.com
  mysql:
    password: resourcespace_mysql_password
    ro_password: resourcespace_readonly_mysql_password
  nginx:
    server_name: resourcespace.example.com
cantaloupe:
  nginx:
    server_name: images.example.com
imagehub:
  public: true
  app_secret: imagehub_app_secret_md5
  resourcespace_api_url: https://resourcespace.example.com/api/
  resourcespace_api_username: admin
  datahub_url: https://datahub.example.com
  credit_suffix_nl: Organization
  credit_suffix_en: Organization
  cantaloupe_url: https://images.example.com/iiif/2/
  service_url: https://imagehub.example.com/iiif/2/
  adfs_key: RoleName
  adfs_values:
    - ResourceGroupUser
    - Archivist
    - Admin
    - Superadmin
  authentication_url: https://imagehub.example.com/public/authenticate
  auth_description: 'Organization requires that you log in with your organisation account to view this content.'
  auth_label: 'Login to Organization'
  mysql:
    password: imagehub_mysql_password
  nginx:
    server_name: imagehub.example.com
condition_reports:
  service_url: https://conditionreports.example.com/iiif/3/
  manual_object_creation_enabled: true
  external_loans_enabled: false
  tms_api_url: https://datahub.example.com/loan_projects.php
  tms_api_username: condition_reports_basic_auth_user
  tms_api_password: condition_reports_basic_auth_password
  local_login_enabled: false
  sso:
    enabled: true
    tenant_id: microsoft_entra_directory_tenant_id
    client_id: microsoft_entra_application_client_id
    client_secret: microsoft_entra_client_secret_value
    role_user: ConditionReports.User
    role_read_only: ConditionReports.ReadOnly
    role_admin: ConditionReports.Admin
  nginx:
    server_name: conditionreports.example.com
```

See the [condition reports SSO guide](https://github.com/Hero-Solutions/iiif-condition-reports/blob/main/docs/sso-entra.md) for the Microsoft Entra app registration and user assignment procedure.

For MuseumPlus, merge the [additional host variables](roles/museumplus-oai-adapter/examples/host-vars-additions.yml)
into the existing `museumplus_oai_adapter` block in the host-specific configuration.
A nonempty `museumplus.webpublication_ids` list selects records matching any of
the configured publication IDs. If the list is missing or empty, set
`museumplus.org_units` to a nonempty list of MuseumPlus organisation codes.
The template writes only the selected filter. Invalid active filters stop deployment.
The adapter still uses the publication flags on each returned record to select its OAI sets.
The next regular import starts at offset zero after a filter change.

The role generates `.env` from `templates/adapter-env.j2`, runs migrations and
checks that the adapter checkout includes the museum groups, archive code and
migrations. The adapter uses the MuseumPlus object ID as the priref in all four
sets. After switching from Axiell identifiers, rebuild the saved records or let
the next full import finish before harvesting the sets again.

Composer installs without scripts. The role then writes `.env`, removes and
recreates only the shared cache directory, and runs the Composer post-install
scripts before migrations. The scripts rebuild the production cache; there is
no separate cache clear afterwards.

Raw XML and JSON are retained in `<repo_dir>/shared/museumplus-raw`, linked from
`var/museumplus-raw`. Stop active imports before the first rollout: an existing
local archive is moved there without overwriting. Conflicting archive locations
stop deployment for manual resolution. Include this shared directory in backups.

MuseumPlus has its own daily cronjob, by default at **18:00 server time**.
Set `import_cron_hour`, `import_cron_minute` or `import_cron_enabled` in its block
to change it. The previous generated MuseumPlus entry is removed from the shared
20:00 import script; other pipeline entries keep their schedule. Imports resume
an unfinished round or start a new one after completion. Logs append to
`<repo_dir>/shared/log/import.log`. Remove any separately installed manual resume
cronjob yourself if it duplicates this schedule.

Local checks: `php -n -d allow_url_fopen=0 configuration-management/tests/museumplus-role.php`
from the workspace root. These use PHP with synthetic settings; they do not run
Ansible, load inventory or contact a server.

`condition_reports.manual_object_creation_enabled` defaults to `true`. Set it to
`false` to disable manually creating objects. The role writes
`MANUAL_OBJECT_CREATION_ENABLED=1` or `0` to the generated application `.env`,
after copying its template and before installing the application. Existing object
editing and Datahub imports remain available.

For TMS loans and exhibitions, set `condition_reports.external_loans_enabled`
to `true` and provide `tms_api_url`, `tms_api_username` and `tms_api_password`.
Use the base HTTPS URL without pagination parameters and the original Basic Auth
password, not its hash or a database password. The role writes these four settings
to the generated application `.env` after copying its template and before
installing the application. Missing settings default to disabled and empty strings.
Credential output is suppressed with `no_log`; file permissions remain `0640`.
The template does not need additional TMS lines. The daily `app:tms:sync` cronjob
is separate; schedule it after the completed dump and object harvest.

Local settings/quoting check: `php -n -d allow_url_fopen=0 configuration-management/tests/condition-reports-tms.php`.
This uses synthetic settings and the local Symfony parser; it does not run Ansible,
load inventory or read an existing `.env`.

It is recommended to randomly generate the following passwords (the longer the better, minimum 16 characters recommended):
* mariadb_root_password (if you are not running any MariaDB instance on the controlled machine yet)
* mongodb_root_password (make sure you use the same password for both `datahub` and `datahub_dashboard`)
* dashboard_user_password
* datahub_admin_password
* datahub_consumer_password
* dashboard_user_password
* resourcespace_admin_password
* resourcespace_mysql_password
* resourcespace_readonly_mysql_password
* imagehub_app_secret_md5 (this ought be a random MD5 hash)
* imagehub_mysql_password
* condition_reports_admin_password
* museumplus_oai_adapter_app_secret
* museumplus_oai_adapter_mysql_password
* museumplus_password

After you are happy about the configuration of your host_vars, you can execute the play on the control machine to install everything on the controlled machine:
```
ansible-playbook -i /etc/ansible/environments/vkc play.yml
```

## License

[Zero-Clause BSD (0BSD)](LICENSE)
