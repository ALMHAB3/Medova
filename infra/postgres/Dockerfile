FROM postgres:18
COPY init/ /docker-entrypoint-initdb.d/
COPY database.sql /usr/local/share/medova/database.sql
