idf_component_register(
  SRCS otlp_http.c
  INCLUDE_DIRS include
  PRIV_REQUIRES esp_http_client mbedtls
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
