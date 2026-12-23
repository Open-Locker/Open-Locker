cmake_minimum_required(VERSION 3.16)

include($ENV{IDF_PATH}/tools/cmake/project.cmake)
if(NOT IDF_TARGET STREQUAL "esp32s3")
  message(FATAL_ERROR "The firmware runs only on the ESP32-S3 (ADR-0091), not on ${IDF_TARGET}. "
                      "If an old sdkconfig selects it, delete that file and the build folder.")
endif()
project(locker-firmware)
