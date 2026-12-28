# ESP-IDF adapters tested on the host: the Linux target, with the SDK below
# them replaced by CMock mocks generated from the real headers.
#   idf.py --preview set-target linux build && ./build/idf_host_test.elf
cmake_minimum_required(VERSION 3.16)

set(COMPONENTS main)
list(APPEND EXTRA_COMPONENT_DIRS
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_mqtt_espidf"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/espressif__mqtt"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_softap_espidf"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_softap_portal"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_domain"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_ports"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_storage_nvs"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_otlp_http"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/esp_http_client"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_psram"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/esp_psram"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_usb_console"
     "${CMAKE_CURRENT_LIST_DIR}/../../components/lc_net_wifi"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/esp_driver_uart"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/protocomm"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/network_provisioning"
     "${CMAKE_CURRENT_LIST_DIR}/mocks/esp_http_server"
     "$ENV{IDF_PATH}/tools/mocks/esp_event/"
     "$ENV{IDF_PATH}/tools/mocks/esp_wifi/"
     "$ENV{IDF_PATH}/tools/mocks/esp_netif/"
     "$ENV{IDF_PATH}/tools/mocks/lwip/"
     "$ENV{IDF_PATH}/tools/mocks/esp_timer/"
     "$ENV{IDF_PATH}/tools/mocks/esp-tls/"
     "$ENV{IDF_PATH}/tools/mocks/tcp_transport/")

include($ENV{IDF_PATH}/tools/cmake/project.cmake)
# The mocked lwip has no Kconfig, but the header of the SNTP helper reads this option.
idf_build_set_property(COMPILE_DEFINITIONS "CONFIG_LWIP_SNTP_MAX_SERVERS=1" APPEND)
project(idf_host_test)
