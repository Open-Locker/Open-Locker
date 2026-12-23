idf_component_register(
  SRCS psram.c
  INCLUDE_DIRS include
  PRIV_REQUIRES esp_psram heap log
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
