# The Linux target runs the tests of psram.c against mocks.
if(CONFIG_SPIRAM OR IDF_TARGET STREQUAL "linux")
  set(source psram.c)
else()
  set(source psram_none.c)
endif()

idf_component_register(
  SRCS ${source}
  INCLUDE_DIRS include
  PRIV_REQUIRES esp_psram heap log
)
target_compile_options(${COMPONENT_LIB} PRIVATE -Werror)
