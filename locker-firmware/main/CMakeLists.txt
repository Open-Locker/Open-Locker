idf_component_register(
  SRCS app_main.c owner_task.c owner_queue.c mqtt_session.c bench.c bus_guard.c console_glue.c button_task.c tracing.c
  REQUIRES lc_domain lc_ports lc_application lc_button lc_journal lc_mqtt_codec lc_mqtt_espidf lc_net_wifi lc_softap_espidf
           lc_panel_bridge lc_trace lc_otlp_http lc_psram lc_crash_report
           lc_rs485_lock_board lc_serial_uart lc_storage_nvs lc_usb_console
           esp_timer esp_system esp_hw_support esp_app_format mbedtls esp_driver_gpio
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
