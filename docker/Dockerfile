# hcpy (https://github.com/hcpy2-0/hcpy, MIT-Lizenz) in einer festen, getesteten Fassung
FROM python:3.13-slim
ARG HCPY_COMMIT=55fd8caa8751f15c2df782735e5082f98d24a426
WORKDIR /app
RUN pip install --no-cache-dir pyyaml pycryptodome websocket-client paho-mqtt==1.6.1 click click-config-file
ADD https://github.com/hcpy2-0/hcpy/archive/${HCPY_COMMIT}.tar.gz /tmp/hcpy.tar.gz
RUN tar xzf /tmp/hcpy.tar.gz -C /app --strip-components=1 && rm /tmp/hcpy.tar.gz
COPY zeige.py ./
CMD ["python3", "-u", "hc2mqtt.py", "--config", "./config/config.ini"]
