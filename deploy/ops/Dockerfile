FROM ghcr.io/yusufarst/kasir-latansa@sha256:0115feaf404e2b003d5047e4c07c771ebf44dd3e5a0ea0778a2113a396aebb32
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD pgrep -f "artisan kasir:ops" > /dev/null || exit 1
CMD ["php", "artisan", "kasir:ops"]
