/*
 * lc_psram against a mocked PSRAM driver. CMock fails a call that no test
 * expects, so each test also proves what is not called.
 */
#include "Mockesp_psram.h"
#include "Mockesp_psram_extram.h"
#include "lc_psram/psram.h"
#include "unity.h"

static void start(void)
{
    Mockesp_psram_Init();
    Mockesp_psram_extram_Init();
}

static void verify(void)
{
    Mockesp_psram_Verify();
    Mockesp_psram_extram_Verify();
}

static void test_a_defective_psram_is_not_given_to_the_heap(void)
{
    start();
    esp_psram_is_initialized_ExpectAndReturn(true);
    esp_psram_extram_test_ExpectAndReturn(false);

    TEST_ASSERT_FALSE(lc_psram_start());
    verify();
}

static void test_without_a_psram_nothing_is_tested(void)
{
    start();
    esp_psram_is_initialized_ExpectAndReturn(false);

    TEST_ASSERT_FALSE(lc_psram_start());
    verify();
}

static void test_a_good_psram_joins_the_heap_after_its_test(void)
{
    start();
    esp_psram_is_initialized_ExpectAndReturn(true);
    esp_psram_extram_test_ExpectAndReturn(true);
    esp_psram_extram_add_to_heap_allocator_ExpectAndReturn(ESP_OK);
    esp_psram_extram_reserve_dma_pool_ExpectAndReturn(32 * 1024, ESP_OK);

    TEST_ASSERT_TRUE(lc_psram_start());
    verify();
}

void psram_tests(void);
void psram_tests(void)
{
    RUN_TEST(test_a_defective_psram_is_not_given_to_the_heap);
    RUN_TEST(test_without_a_psram_nothing_is_tested);
    RUN_TEST(test_a_good_psram_joins_the_heap_after_its_test);
}
