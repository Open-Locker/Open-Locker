# Replaces ESP-IDF's PSRAM driver, which has no Linux target, with a CMock mock
# of its real headers. Linux target only.
set(psram_dir "$ENV{IDF_PATH}/components/esp_psram")
idf_component_mock(INCLUDE_DIRS "${psram_dir}/include" "${psram_dir}/include/esp_private"
                   MOCK_HEADER_FILES ${psram_dir}/include/esp_psram.h
                                     ${psram_dir}/include/esp_private/esp_psram_extram.h
                   REQUIRES esp_common
                   )
