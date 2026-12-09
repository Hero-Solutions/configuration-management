#!/bin/bash
{% for cronjob in cronjobs %}
{% if cronjob in (cron_after_import | default([])) %}
if [ "$import_status" = 0 ]; then
  {{ cronjob }}
fi
{% else %}
{{ cronjob }}
{% if cron_import_command is defined and cronjob == cron_import_command %}
import_status=$?
{% endif %}
{% endif %}
{% endfor %}
