FROM php:8.3-cli-bookworm AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends git \
    && rm -rf /var/lib/apt/lists/*

FROM base AS libraries
WORKDIR /usr/src

RUN apt-get update \
    && apt-get install -y --no-install-recommends automake \
    && git clone https://github.com/nemequ/liblzf.git \
    && cd liblzf \
    && git checkout --detach fb25820c3c0aeafd127956ae6c115063b47e459a \
    && autoreconf -fi \
    && CFLAGS=-fPIC ./configure --prefix=/opt/liblzf \
    && make install

RUN git clone --depth=1 --branch v1.9.4 https://github.com/lz4/lz4.git \
    && make -C lz4/lib -j"$(nproc)" PREFIX=/opt/liblz4 install

RUN git clone --depth=1 --branch v1.5.5 https://github.com/facebook/zstd.git \
    && make -C zstd/lib -j"$(nproc)" PREFIX=/opt/libzstd install

FROM base
LABEL org.opencontainers.image.source="https://github.com/phpredis/phpredis"
COPY --from=libraries /opt/ /opt/
