# Replaces ESP-IDF's HTTP client with a CMock mock of its real header, so the
# test sees each call of the collector adapter. Linux target only.
set(http_client_dir "$ENV{IDF_PATH}/components/esp_http_client")
idf_component_mock(INCLUDE_DIRS "${http_client_dir}/include"
                   MOCK_HEADER_FILES ${http_client_dir}/include/esp_http_client.h
                   REQUIRES esp_event esp_security
                   )
