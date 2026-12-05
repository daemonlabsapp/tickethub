# Caddy for TicketHub: terminates HTTPS in front of the app container.
#
# The official image plus three DNS-provider modules, so TICKETHUB_TLS=dns can
# get a publicly trusted certificate for a site that is not reachable from the
# internet. Versions are pinned; bump them together and let CI's compose smoke
# test validate every mode.
#
# Go cross-compiles, so the builder runs natively and targets the requested
# architecture (amd64/arm64) — no slow emulated compile.
#
# The Caddy version comes from the builder image's own CADDY_VERSION, so
# bumping the two image tags (as Dependabot does) really upgrades Caddy.
FROM --platform=$BUILDPLATFORM caddy:2.11.9-builder@sha256:cda07fe9d82728c7ac44d844306d435e98131423dc7b114f05a8a8ecfff94707 AS build
ARG TARGETOS
ARG TARGETARCH
RUN GOOS=$TARGETOS GOARCH=$TARGETARCH xcaddy build "$CADDY_VERSION" \
    --with github.com/caddy-dns/cloudflare@v0.2.4 \
    --with github.com/caddy-dns/azure@v0.6.0 \
    --with github.com/caddy-dns/route53@v1.6.2

FROM caddy:2.11.9@sha256:4851e54a46b206517c574821bb5cc67f170d2156041e9fbc4c9193b45e84a75b
COPY --from=build /usr/bin/caddy /usr/bin/caddy
# Fails the build if the binary and the image disagree on the version.
RUN caddy version | grep -qF "$CADDY_VERSION"
COPY start.sh /usr/local/bin/tickethub-caddy
RUN sed -i 's/\r$//' /usr/local/bin/tickethub-caddy && chmod 755 /usr/local/bin/tickethub-caddy

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD wget -q --spider http://127.0.0.1:2019/config/ || exit 1

CMD ["tickethub-caddy"]
