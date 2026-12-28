# Fresh-site check image, built by tests/fresh-site/run.py as iarf-fresh-wp:7.2-php8.5-bp14.5.8.
# The pinned WordPress 7.2 / PHP 8.5 image, WP-CLI and BuddyPress with their checksums, and the
# files driver.py needs. The package under test is not in the image: run.py copies it in.
FROM wordpress:7.2-php8.5-apache@sha256:3c32072a5633d6bb7ecaa3ed81f55c340c591523ea72622e53a1c8ab9b4f0f07

ARG WP_CLI_VERSION=2.12.0
ARG WP_CLI_SHA256=ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c
ARG BUDDYPRESS_VERSION=14.5.8
ARG BUDDYPRESS_SHA256=48727b7f72ad872f1d2a8c25e34be3aa89d915cf0a21c0aed9f423f65ab0e729

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates curl python3; \
    rm -rf /var/lib/apt/lists/*; \
    mkdir -p /opt/iarf-fresh/src; \
    curl -fsSL -o /usr/local/bin/wp "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"; \
    echo "${WP_CLI_SHA256}  /usr/local/bin/wp" | sha256sum -c -; \
    chmod 0755 /usr/local/bin/wp; \
    curl -fsSL -o /opt/iarf-fresh/src/buddypress.zip "https://downloads.wordpress.org/plugin/buddypress.${BUDDYPRESS_VERSION}.zip"; \
    echo "${BUDDYPRESS_SHA256}  /opt/iarf-fresh/src/buddypress.zip" | sha256sum -c -

COPY driver.py probe.php iarf-fresh-site-mu.php /opt/iarf-fresh/
