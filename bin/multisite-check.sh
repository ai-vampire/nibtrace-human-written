#!/bin/bash
# Manual network check for the plugin's site lifecycle (milestone M1).
#
# Runs inside the cli container of the network environment, on a fresh network:
#   npx wp-env start --config=.wp-env.multisite.json
#   npx wp-env reset development --config=.wp-env.multisite.json
#   npx wp-env run --config=.wp-env.multisite.json cli bash wp-content/nibtrace-dev/bin/multisite-check.sh
#
# It network-activates the plugin, creates sites before and after that, deletes a site that
# chose data deletion, and uninstalls. The plugin folder is the source tree (a bind mount),
# so the uninstall uses --skip-delete; never drop that flag.
set -u

tables() { wp db query "SHOW TABLES LIKE '$1'" --skip-column-names | tr '\n' ' '; }
site_id() { wp eval "echo get_id_from_blogname( '$1' );"; }
site_url() { wp eval "echo get_home_url( $1, '/' );"; }
prefix=$(wp db prefix)

echo "WordPress $(wp core version), PHP $(php -r 'echo PHP_VERSION;'), multisite: $(wp eval 'echo is_multisite() ? "yes" : "no";')"
wp site create --slug=before --title=Before --quiet >/dev/null
before_id=$(site_id before)
wp plugin activate nibtrace-human-written --network
echo "main site tables:                      $(tables "${prefix//_/\\_}nibtrace%")"
wp site create --slug=after --title=After --quiet >/dev/null
after_id=$(site_id after)
echo "site ids: before=$before_id after=$after_id"
echo "after (created while network-active):  $(tables "${prefix//_/\\_}${after_id}\_nibtrace%")"
echo "before, before its first load:         [$(tables "${prefix//_/\\_}${before_id}\_nibtrace%")]"
wp --url="$(site_url "$before_id")" option get siteurl >/dev/null
echo "before, after one load:                $(tables "${prefix//_/\\_}${before_id}\_nibtrace%")"

wp --url="$(site_url "$after_id")" option update nibtrace_settings '{"post_types":["post"],"delete_data_on_uninstall":true}' --format=json
wp site delete "$after_id" --yes
echo "after, deleted with deletion chosen:   [$(tables "${prefix//_/\\_}${after_id}\_nibtrace%")]"

wp --url="$(site_url "$before_id")" option update nibtrace_settings '{"post_types":["post"],"delete_data_on_uninstall":true}' --format=json
wp plugin deactivate nibtrace-human-written --network
wp plugin uninstall nibtrace-human-written --skip-delete
echo "main site after uninstall (kept):      $(tables "${prefix//_/\\_}nibtrace%")"
echo "before after uninstall (deleted):      [$(tables "${prefix//_/\\_}${before_id}\_nibtrace%")]"
echo "main schema version after uninstall:   $(wp option get nibtrace_schema_version 2>/dev/null || echo none)"
test -f wp-content/plugins/nibtrace-human-written/nibtrace-human-written.php && echo "plugin files still present"
if [ -f wp-content/debug.log ]; then tail -5 wp-content/debug.log; else echo "no debug.log"; fi
