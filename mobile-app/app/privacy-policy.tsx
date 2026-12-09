import React from 'react';
import { useTranslation } from 'react-i18next';
import { Linking, Platform, StyleSheet, useWindowDimensions, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { ActivityIndicator, HelperText, Surface, Text, useTheme } from 'react-native-paper';

import { getApiBaseUrl } from '@/src/api/baseUrl';
import { privacyPolicyState } from '@/src/features/privacy/privacyPolicyState';
import TermsHtml from '@/src/features/terms/TermsHtml';
import { isOpenableTermsLink } from '@/src/features/terms/termsLink';
import { useGetPrivacyPolicyQuery } from '@/src/store/generatedApi';
import { OPEN_LOCKER_DESIGN_TOKENS } from '@/src/theme/tokens';
import { AppButton } from '@/src/ui';

/**
 * The privacy policy of the selected server (ADR-0090). Each operator publishes
 * their own, so the text comes from the server, not from the app. Reachable
 * before and after sign-in.
 */
export default function PrivacyPolicyScreen() {
  const { t } = useTranslation();
  const theme = useTheme();
  const { fontScale } = useWindowDimensions();
  const query = useGetPrivacyPolicyQuery({}, { refetchOnMountOrArgChange: true });
  const state = privacyPolicyState(query);

  if (state.kind === 'loading') {
    return (
      <SafeAreaView style={[styles.safe, { backgroundColor: theme.colors.background }]}>
        <View style={styles.centered}>
          <ActivityIndicator />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView
      style={[styles.safe, { backgroundColor: theme.colors.background }]}
      edges={['bottom']}
    >
      <View style={styles.container}>
        <Text variant="bodySmall" style={styles.metaText}>
          {[
            t('privacy.server', { value: getApiBaseUrl() }),
            state.kind === 'ready' ? t('terms.version', { value: state.policy.version }) : null,
            state.kind === 'ready'
              ? t('terms.publishedAt', { value: new Date(state.policy.published_at) })
              : null,
          ]
            .filter(Boolean)
            .join(' · ')}
        </Text>

        {state.kind === 'ready' ? (
          <Surface
            style={[styles.contentCard, { backgroundColor: theme.colors.surface }]}
            elevation={1}
          >
            <TermsHtml
              html={state.policy.content}
              textColor={theme.colors.onSurface}
              linkColor={theme.colors.primary}
              // Android WebViews already scale text with the system font size; iOS WebViews do not.
              fontScale={Platform.OS === 'ios' ? fontScale : 1}
              onOpenLink={async (href) => {
                if (isOpenableTermsLink(href)) {
                  await Linking.openURL(href).catch(() => undefined);
                }
              }}
              dom={{ style: { flex: 1 } }}
            />
          </Surface>
        ) : null}

        {state.kind === 'notPublished' ? (
          <Text variant="bodyMedium">{t('privacy.notPublished')}</Text>
        ) : null}

        {state.kind === 'failed' ? (
          <>
            <HelperText type="error">
              {t('privacy.loadFailed', { status: state.status })}
            </HelperText>
            <AppButton mode="contained" onPress={() => void query.refetch()}>
              {t('privacy.retry')}
            </AppButton>
          </>
        ) : null}
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1 },
  container: {
    flex: 1,
    paddingHorizontal: OPEN_LOCKER_DESIGN_TOKENS.spacing.lg,
    paddingTop: OPEN_LOCKER_DESIGN_TOKENS.spacing.lg,
    paddingBottom: OPEN_LOCKER_DESIGN_TOKENS.spacing.xl,
    gap: OPEN_LOCKER_DESIGN_TOKENS.spacing.sm,
  },
  contentCard: {
    flex: 1,
    padding: OPEN_LOCKER_DESIGN_TOKENS.spacing.md,
    borderRadius: OPEN_LOCKER_DESIGN_TOKENS.radius.md,
  },
  metaText: { opacity: 0.7 },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center' },
});
