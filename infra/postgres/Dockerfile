FROM postgres:18
COPY init/ /docker-entrypoint-initdb.d/
COPY database.sql audit-role.sql /usr/local/share/medova/
