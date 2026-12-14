FROM ghcr.io/yusufarst/kasir-latansa@sha256:7a33d549b75743d084bad03aa2dcb4ed051182eb68bb2300e68fd3bcf82b65b1
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD pgrep -f "artisan kasir:ops" > /dev/null || exit 1
CMD ["php", "artisan", "kasir:ops"]
