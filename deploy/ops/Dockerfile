FROM ghcr.io/yusufarst/kasir-latansa@sha256:e847d886e04f2ffdc24b108a06024531efb21cba1749dfa1768033b956c5e5e5
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD pgrep -f "artisan kasir:ops" > /dev/null || exit 1
CMD ["php", "artisan", "kasir:ops"]
