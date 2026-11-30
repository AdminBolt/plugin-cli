# A clean AlmaLinux 9 server with systemd, for `bolt-plugin panel`.
#
# Nothing AdminBolt is in the image: `bolt-plugin panel up` runs the public
# installer inside the container on first start, exactly as on a fresh VPS,
# so the panel you test against is the one administrators run.
FROM almalinux/9-init

# What a server image has and a container image does not: ss (the installer
# checks port 8443 with it) and the tools the installer assumes. The
# container image ships curl-minimal, which conflicts with the full libcurl
# the installer adds, so it is swapped for the full one here. semanage and
# the targeted policy store are on every server image; mail provisioning
# calls semanage, and it needs the store even with SELinux off.
RUN dnf -y swap curl-minimal curl \
 && dnf -y swap libcurl-minimal libcurl \
 && dnf -y install iproute which hostname procps-ng findutils util-linux less vim-minimal tar \
      policycoreutils-python-utils selinux-policy-targeted \
 && dnf clean all

WORKDIR /root
