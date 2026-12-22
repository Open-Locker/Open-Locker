idf_component_register(
  SRCS ring.c tracer.c traced_ports.c log_record.c otlp.c
  INCLUDE_DIRS include
  REQUIRES lc_domain lc_ports
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
