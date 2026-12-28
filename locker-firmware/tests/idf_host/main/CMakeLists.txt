idf_component_register(SRCS "test_mqtt_transport.c" "test_softap.c" "test_nvs_stores.c" "test_otlp_http.c" "test_psram.c" "test_usb_console.c" "test_wifi.c"
                       REQUIRES cmock lc_mqtt_espidf espressif__mqtt lc_softap_espidf lc_softap_portal
                                protocomm network_provisioning lc_storage_nvs lc_otlp_http esp_http_client lc_psram esp_psram lc_usb_console lc_net_wifi esp_driver_uart nvs_flash esp_wifi esp_netif esp_event esp_timer)
