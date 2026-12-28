idf_component_register(
  SRCS crash_report.c
  INCLUDE_DIRS include
  PRIV_REQUIRES esp_system espcoredump log
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
