# ZincNet production release

Use Dockerfile.s3 for the integrated release. The regular CI image has a different runtime and does not bundle EZ_THEME. Keep the verified base on the build host. When moving hosts, transfer the built image with docker save/load or a private registry.

Run in a clean Linux checkout with the verified EZ_THEME release directory in THEME. Use only its published files. Rebuild for changes to either repository.


```sh
set -eu
test "$(docker image inspect security-event/xboard:20261111-upstream -f '{{.Id}}')" = sha256:e7d124502b30f8c658fd258f7ab44eb56cce053d8d4111bc8fc80e59263e54cd
rev=$(git rev-parse HEAD)
theme=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["revision"])' "$THEME/release.json")
tag=zincnet/xboard:$(echo "$rev" | cut -c1-8)-$(echo "$theme" | cut -c1-8)
git -c core.eol=lf -c core.autocrlf=false archive --format=tar.gz HEAD Dockerfile.s3 .docker/entrypoint.sh .docker/admin-currency app config database/migrations plugins plugins-core resources routes composer.lock | docker buildx build --network=none --build-context theme="$THEME" --label org.opencontainers.image.revision="$rev" --label net.zinc.theme="$theme" -f Dockerfile.s3 -t "$tag" -
```

Use compose.s3.sample.yaml as compose.yaml and pin XBOARD_IMAGE to the tested tag. Keep .env, google-login.env and .docker/caddy/Caddyfile.s3 on the host. Preserve storage/logs and the existing redis-data volume. Run docker compose up -d --no-deps --no-build xboard. Verify guest configuration, plans, theme assets, admin manifest, Horizon and the scheduler. Keep the old image for rollback.

Startup skips xboard:update. Review schema changes separately and run migrations once per release only when needed. A dependency change requires refreshing the verified base first.

Build the bridge separately with the production Node base (image ID sha256:fbee88710f408daaad6f198bc25d54bf3b303bb78f59f4200f2386d4217c2800). Run docker build --network=none -f waffo-bridge/Dockerfile.s3 -t "zincnet/waffo-bridge:$(git rev-parse --short=8 HEAD)" waffo-bridge and pin WAFFO_IMAGE in compose.yaml. Keep its env file and signing key on the host. Verify its local health endpoint on port 18792.
