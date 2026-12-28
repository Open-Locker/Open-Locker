idf_component_register(
  SRCS panel_bridge.c
  INCLUDE_DIRS include
  PRIV_REQUIRES esp_driver_uart esp_driver_usb_serial_jtag
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
