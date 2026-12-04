# syntax=docker/dockerfile:1
# WAFFRLI customer website BFF (Node 22, Hono) — build context: repository root.
# Holds the customer bearer tokens server-side (Redis sessions); the browser
# only ever gets the HttpOnly session cookie and a CSRF token.
# PID 1 signal handling: compose.prod.yaml runs it with `init: true`.
ARG NODE_VERSION=22

FROM node:${NODE_VERSION}-alpine AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build:bff

FROM node:${NODE_VERSION}-alpine AS deps
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund --ignore-scripts

FROM node:${NODE_VERSION}-alpine AS runtime
ENV NODE_ENV=production BFF_HOST=0.0.0.0 BFF_PORT=8787
WORKDIR /app
COPY --from=deps /app/node_modules ./node_modules
COPY --from=build /app/dist-bff ./dist-bff
COPY frontend/package.json ./
USER node
EXPOSE 8787
HEALTHCHECK --interval=15s --timeout=5s --start-period=10s --retries=5 \
  CMD wget -qO- http://127.0.0.1:8787/bff/health >/dev/null || exit 1
CMD ["node", "dist-bff/server.mjs"]
