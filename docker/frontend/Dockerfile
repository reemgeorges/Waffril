# syntax=docker/dockerfile:1
# WAFFRLI customer website — static SPA image (build context: repository root).
# Serves frontend/dist with an index.html fallback. The edge proxy sends only
# non-API paths here; /bff, /api/v1/customer and /app go to the BFF and Reverb.
ARG NODE_VERSION=22
ARG NGINX_VERSION=1.27

FROM node:${NODE_VERSION}-alpine AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build && find dist -name '*.map' -delete

FROM nginxinc/nginx-unprivileged:${NGINX_VERSION}-alpine AS runtime
COPY docker/frontend/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
EXPOSE 8080
