FROM ghcr.io/yusufarst/kasir-latansa@sha256:4d2cf87a0f0966dda079e7cdfe495a36b03a193ca0652ec43f9e469c08eb452f
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD pgrep -f "artisan kasir:ops" > /dev/null || exit 1
CMD ["php", "artisan", "kasir:ops"]
