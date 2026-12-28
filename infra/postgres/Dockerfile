FROM postgres:18
# From the signed repository of PostgreSQL itself (PGDG), which the image has already set up for its own packages.
RUN apt-get update && apt-get install -y --no-install-recommends pgbackrest && rm -rf /var/lib/apt/lists/*
COPY init/ /docker-entrypoint-initdb.d/
COPY database.sql audit-role.sql /usr/local/share/medova/
