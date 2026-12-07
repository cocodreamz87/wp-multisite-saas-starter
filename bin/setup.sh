#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

if ! command -v docker >/dev/null 2>&1; then
	echo "Docker is required." >&2
	exit 1
fi

if [[ ! -f .env ]]; then
	cp .env.example .env
	echo "Wrote .env from .env.example"
fi

set -a
# shellcheck disable=SC1091
source .env
set +a

wp() {
	docker compose --profile tools run -T --rm wpcli "$@"
}

docker compose up -d db wordpress mailpit

echo "Waiting for WordPress…"
ready=0
for _ in $(seq 1 40); do
	if wp db check >/dev/null 2>&1; then
		ready=1
		break
	fi
	sleep 3
done

if [[ "$ready" -ne 1 ]]; then
	echo "WordPress did not become ready. Check: docker compose logs wordpress" >&2
	exit 1
fi

if wp core is-installed >/dev/null 2>&1; then
	if ! wp config get MULTISITE >/dev/null 2>&1; then
		echo "WordPress is already installed as a single site. Reset and run setup again:" >&2
		echo "  docker compose down -v && ./bin/setup.sh" >&2
		exit 1
	fi
	echo "Multisite is already installed."
else
	wp core multisite-install \
		--url="${WP_URL:-http://localhost:8080}" \
		--title="SaaS Starter" \
		--admin_user="${WP_ADMIN_USER:-admin}" \
		--admin_password="${WP_ADMIN_PASSWORD:-admin}" \
		--admin_email="${WP_ADMIN_EMAIL:-dev@example.com}" \
		--skip-email
fi

# Subdirectory multisite on localhost:8080 needs the port in the domain constant.
domain="$(php -r '$u = parse_url(getenv("WP_URL") ?: "http://localhost:8080"); $h = $u["host"] ?? "localhost"; if (!empty($u["port"])) { $h .= ":" . $u["port"]; } echo $h;')"
wp config set MULTISITE true --raw
wp config set SUBDOMAIN_INSTALL false --raw
wp config set DOMAIN_CURRENT_SITE "$domain"
wp config set PATH_CURRENT_SITE '/'
wp config set SITE_ID_CURRENT_SITE 1 --raw
wp config set BLOG_ID_CURRENT_SITE 1 --raw

wp plugin activate saas-provisioner --network
wp theme enable local-service --network
wp theme activate local-service
wp rewrite structure '/%postname%/' --hard

existing="$(wp post list --post_type=page --name=plans --field=ID --format=ids | tr -cd '0-9')"
if [[ -z "$existing" ]]; then
	page_id="$(wp post create \
		--post_type=page \
		--post_title="Plans" \
		--post_name=plans \
		--post_status=publish \
		--post_content="$(cat "$root/docker/front-page.html")" \
		--porcelain | tr -cd '0-9')"
	wp option update show_on_front page
	wp option update page_on_front "$page_id"
fi

cat <<EOF

SaaS Starter is up.
  Site     ${WP_URL:-http://localhost:8080}
  Admin    ${WP_URL:-http://localhost:8080}/wp-admin
           user ${WP_ADMIN_USER:-admin}
  Mail     http://localhost:8025
  Tenants  ${WP_URL:-http://localhost:8080}/wp-admin/network/admin.php?page=saas-provisioner

Next:
  1. Put a Stripe test secret key in .env (or on the Tenants screen).
  2. Create a recurring Price in the Stripe test dashboard and paste its price_ id.
  3. Forward webhooks and copy the signing secret:

     docker compose --profile stripe up stripe

     Put that whsec_ value in .env as STRIPE_WEBHOOK_SECRET, or paste it on the Tenants screen.
     If you use .env, recreate WordPress so it picks up the new value:

     docker compose up -d --force-recreate wordpress

  Test card: 4242 4242 4242 4242, any future date, any CVC.

EOF
