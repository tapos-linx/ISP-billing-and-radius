FROM alpine:latest
RUN apk add --no-cache python3
COPY exporter.py /usr/local/bin/exporter.py
RUN chmod 755 /usr/local/bin/exporter.py
USER nobody
EXPOSE 9812
CMD ["python3", "/usr/local/bin/exporter.py"]
