import React from 'react';
import { router } from 'expo-router';
import { ScrollView, StyleSheet, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { SafeAreaView } from 'react-native-safe-area-context';
import { HelperText, Surface, Text, useTheme } from 'react-native-paper';

import { baseApi } from '@/src/store/baseApi';
import { clearPersistedAuth } from '@/src/store/authStorage';
import { clearCredentials } from '@/src/store/authSlice';
import {
  useGetUserQuery,
  usePostLogoutMutation,
  usePutPasswordMutation,
  usePutProfileMutation,
} from '@/src/store/generatedApi';
import { useAppDispatch } from '@/src/store/hooks';
import { useUserName } from '@/src/auth/useUserName';
import { OPEN_LOCKER_DESIGN_TOKENS } from '@/src/theme/tokens';
import { AppButton, AppTextInput, LanguageToggle } from '@/src/ui';
import { getApiErrorMessage } from '@/src/store/apiErrorMessage';

export default function AccountScreen() {
  const { t } = useTranslation();
  const dispatch = useAppDispatch();
  const userName = useUserName();
  const accountInitial = (userName?.trim().charAt(0) || 'A').toUpperCase();
  const theme = useTheme();
  const { data: user, refetch } = useGetUserQuery({});
  const [updateProfile, updateProfileState] = usePutProfileMutation();
  const [changePassword, changePasswordState] = usePutPasswordMutation();
  const [logoutCurrentSession] = usePostLogoutMutation();

  const [firstName, setFirstName] = React.useState('');
  const [lastName, setLastName] = React.useState('');
  const [email, setEmail] = React.useState('');
  const [currentPassword, setCurrentPassword] = React.useState('');
  const [newPassword, setNewPassword] = React.useState('');
  const [newPasswordConfirmation, setNewPasswordConfirmation] = React.useState('');
  const [profileMessage, setProfileMessage] = React.useState<string | null>(null);
  const [passwordMessage, setPasswordMessage] = React.useState<string | null>(null);

  // Refill the form whenever a fresh user arrives (initial load or refetch).
  const [formUser, setFormUser] = React.useState<typeof user>(undefined);
  if (user && user !== formUser) {
    setFormUser(user);
    setFirstName(user.first_name);
    setLastName(user.last_name ?? '');
    setEmail(user.email);
  }

  const clearSession = React.useCallback(async () => {
    await clearPersistedAuth();
    dispatch(baseApi.util.resetApiState());
    dispatch(clearCredentials());
  }, [dispatch]);

  const onLogout = React.useCallback(async () => {
    try {
      await logoutCurrentSession({}).unwrap();
    } catch {
      // ignore network/logout race and clear local session anyway
    } finally {
      await clearSession();
    }
  }, [clearSession, logoutCurrentSession]);

  const onSaveProfile = React.useCallback(async () => {
    setProfileMessage(null);
    const trimmedFirstName = firstName.trim();
    const trimmedLastName = lastName.trim();
    if (!trimmedFirstName || !trimmedLastName) {
      setProfileMessage(t('account.profileNamesRequired'));
      return;
    }
    const normalizedNewEmail = email.trim().toLowerCase();
    const previousEmail = user?.email?.trim().toLowerCase() ?? null;
    const emailChanged = previousEmail !== null && previousEmail !== normalizedNewEmail;
    try {
      await updateProfile({
        updateProfileRequest: {
          first_name: trimmedFirstName,
          last_name: trimmedLastName,
          email: email.trim(),
        },
      }).unwrap();
      await refetch();
      setProfileMessage(
        emailChanged ? t('account.profileUpdatedVerifyEmail') : t('account.profileUpdated'),
      );
    } catch (error) {
      setProfileMessage(getApiErrorMessage(error, t));
    }
  }, [email, firstName, lastName, refetch, t, updateProfile, user?.email]);

  const onChangePassword = React.useCallback(async () => {
    setPasswordMessage(null);
    try {
      await changePassword({
        changePasswordRequest: {
          current_password: currentPassword,
          password: newPassword,
          password_confirmation: newPasswordConfirmation,
        },
      }).unwrap();
      setCurrentPassword('');
      setNewPassword('');
      setNewPasswordConfirmation('');
      setPasswordMessage(t('account.passwordUpdated'));
    } catch (error) {
      setPasswordMessage(getApiErrorMessage(error, t));
    }
  }, [changePassword, currentPassword, newPassword, newPasswordConfirmation, t]);

  return (
    <SafeAreaView
      style={[styles.safe, { backgroundColor: theme.colors.background }]}
      edges={['bottom']}
    >
      <ScrollView contentContainerStyle={styles.container}>
        <Surface
          elevation={2}
          style={[styles.profileHero, { backgroundColor: theme.colors.surfaceVariant }]}
        >
          <View style={[styles.heroAvatar, { backgroundColor: theme.colors.primaryContainer }]}>
            <Text style={[styles.heroAvatarInitial, { color: theme.colors.onPrimaryContainer }]}>
              {accountInitial}
            </Text>
          </View>
          <Text variant="headlineSmall" style={styles.heroName}>
            {userName ?? t('common.unknownUser')}
          </Text>
        </Surface>

        <View
          style={[
            styles.sectionCard,
            { backgroundColor: theme.colors.surface, borderColor: theme.colors.outlineVariant },
          ]}
        >
          <Text variant="titleSmall" style={styles.sectionTitle}>
            {t('account.language')}
          </Text>
          <Text variant="bodySmall" style={styles.sectionDescription}>
            {t('account.languageHint')}
          </Text>
          <LanguageToggle />
        </View>

        <View
          style={[
            styles.sectionCard,
            { backgroundColor: theme.colors.surface, borderColor: theme.colors.outlineVariant },
          ]}
        >
          <Text variant="titleSmall" style={styles.sectionTitle}>
            {t('account.profile')}
          </Text>
          <AppTextInput
            label={t('account.firstName')}
            value={firstName}
            onChangeText={setFirstName}
          />
          <AppTextInput label={t('account.lastName')} value={lastName} onChangeText={setLastName} />
          <AppTextInput
            label={t('auth.email')}
            value={email}
            onChangeText={setEmail}
            autoCapitalize="none"
            keyboardType="email-address"
          />
          <AppButton
            mode="contained"
            onPress={() => void onSaveProfile()}
            loading={updateProfileState.isLoading}
          >
            {t('account.saveProfile')}
          </AppButton>
          <HelperText type="info" visible={!!profileMessage}>
            {profileMessage}
          </HelperText>
        </View>

        <View
          style={[
            styles.sectionCard,
            { backgroundColor: theme.colors.surface, borderColor: theme.colors.outlineVariant },
          ]}
        >
          <Text variant="titleSmall" style={styles.sectionTitle}>
            {t('account.changePassword')}
          </Text>
          <AppTextInput
            label={t('account.currentPassword')}
            value={currentPassword}
            onChangeText={setCurrentPassword}
            secureTextEntry
          />
          <AppTextInput
            label={t('account.newPassword')}
            value={newPassword}
            onChangeText={setNewPassword}
            secureTextEntry
          />
          <AppTextInput
            label={t('account.confirmNewPassword')}
            value={newPasswordConfirmation}
            onChangeText={setNewPasswordConfirmation}
            secureTextEntry
          />
          <AppButton
            mode="contained"
            onPress={() => void onChangePassword()}
            loading={changePasswordState.isLoading}
          >
            {t('account.updatePassword')}
          </AppButton>
          <HelperText type="info" visible={!!passwordMessage}>
            {passwordMessage}
          </HelperText>
        </View>

        <AppButton mode="text" onPress={() => router.push('/privacy-policy' as never)}>
          {t('navigation.privacyPolicy')}
        </AppButton>

        <AppButton
          mode="contained"
          buttonColor={theme.colors.errorContainer}
          textColor={theme.colors.onErrorContainer}
          onPress={() => void onLogout()}
          style={styles.logoutButton}
        >
          {t('account.logout')}
        </AppButton>
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1 },
  container: {
    padding: OPEN_LOCKER_DESIGN_TOKENS.spacing.lg,
    justifyContent: 'flex-start',
    gap: OPEN_LOCKER_DESIGN_TOKENS.spacing.sm,
  },
  profileHero: {
    minHeight: 112,
    borderRadius: OPEN_LOCKER_DESIGN_TOKENS.radius.lg,
    paddingHorizontal: OPEN_LOCKER_DESIGN_TOKENS.spacing.lg,
    paddingVertical: OPEN_LOCKER_DESIGN_TOKENS.spacing.md,
    flexDirection: 'row',
    alignItems: 'center',
    gap: OPEN_LOCKER_DESIGN_TOKENS.spacing.md,
    marginBottom: OPEN_LOCKER_DESIGN_TOKENS.spacing.sm,
  },
  heroAvatar: {
    width: 64,
    height: 64,
    borderRadius: 32,
    alignItems: 'center',
    justifyContent: 'center',
  },
  heroAvatarInitial: {
    fontFamily: 'Inter_600SemiBold',
    fontSize: 24,
  },
  heroName: {
    flex: 1,
    fontFamily: 'Inter_700Bold',
  },
  sectionCard: {
    borderWidth: 1,
    borderRadius: OPEN_LOCKER_DESIGN_TOKENS.radius.md,
    padding: OPEN_LOCKER_DESIGN_TOKENS.spacing.md,
    gap: OPEN_LOCKER_DESIGN_TOKENS.spacing.sm,
  },
  sectionTitle: { fontFamily: 'Inter_600SemiBold' },
  sectionDescription: { opacity: 0.72 },
  logoutButton: {
    marginTop: OPEN_LOCKER_DESIGN_TOKENS.spacing.xs,
  },
});
