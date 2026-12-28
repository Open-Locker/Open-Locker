# Replaces ESP-IDF's UART driver with a CMock mock of the calls that the console
# makes. The real header does not compile for Linux, because it needs
# SOC_UART_NUM. Linux target only.
idf_component_mock(INCLUDE_DIRS "include" "include/driver"
                   MOCK_HEADER_FILES ${CMAKE_CURRENT_LIST_DIR}/include/driver/uart.h
                   REQUIRES esp_common freertos
                   )
