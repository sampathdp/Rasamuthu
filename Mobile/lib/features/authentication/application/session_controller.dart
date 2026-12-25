import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/errors/api_exception.dart';
import '../../../core/utils/json.dart';
import '../../../core/offline/invoice_numbers.dart';
import '../../../core/providers.dart';
import '../data/auth_models.dart';

enum SessionStatus { unknown, unauthenticated, authenticated }

class SessionState {
  const SessionState({
    this.status = SessionStatus.unknown,
    this.user,
    this.permissions = const {},
    this.isSuperAdministrator = false,
    this.device = DeviceApproval.unknown,
    this.deviceId,
    this.deviceError,
    this.expiredNotice = false,
    this.viewOnlyAcknowledged = false,
  });

  final SessionStatus status;
  final AppUser? user;
  final Set<String> permissions;
  final bool isSuperAdministrator;
  final DeviceApproval device;

  /// Server ULID of this device, shown on the approval screen.
  final String? deviceId;
  final String? deviceError;

  /// True after the server ended the session (401), to explain why the login screen is shown.
  final bool expiredNotice;

  /// The representative chose to browse while the device awaits approval.
  final bool viewOnlyAcknowledged;

  bool can(String permission) => isSuperAdministrator || permissions.contains(permission);

  bool get deviceActive => device == DeviceApproval.active;

  /// The password was set by an administrator (new account or reset). The server refuses
  /// every other call until the representative chooses their own, so this comes first.
  bool get needsPasswordChange => status == SessionStatus.authenticated && (user?.mustChangePassword ?? false);

  /// Whether the device gate screen must be shown.
  bool get needsDeviceGate =>
      status == SessionStatus.authenticated && !needsPasswordChange && !deviceActive && !viewOnlyAcknowledged;

  SessionState copyWith({
    SessionStatus? status,
    AppUser? user,
    Set<String>? permissions,
    bool? isSuperAdministrator,
    DeviceApproval? device,
    String? deviceId,
    String? deviceError,
    bool clearDeviceError = false,
    bool? expiredNotice,
    bool? viewOnlyAcknowledged,
  }) =>
      SessionState(
        status: status ?? this.status,
        user: user ?? this.user,
        permissions: permissions ?? this.permissions,
        isSuperAdministrator: isSuperAdministrator ?? this.isSuperAdministrator,
        device: device ?? this.device,
        deviceId: deviceId ?? this.deviceId,
        deviceError: clearDeviceError ? null : (deviceError ?? this.deviceError),
        expiredNotice: expiredNotice ?? this.expiredNotice,
        viewOnlyAcknowledged: viewOnlyAcknowledged ?? this.viewOnlyAcknowledged,
      );
}

final sessionProvider = NotifierProvider<SessionController, SessionState>(SessionController.new);

/// Owns the sign-in lifecycle: restore, login, device status, expiry and logout.
class SessionController extends Notifier<SessionState> {
  bool _restoring = false;

  @override
  SessionState build() => const SessionState();

  /// Restores a stored token by calling `auth/me`. Called once at start-up.
  Future<void> restore() async {
    if (_restoring) return;
    _restoring = true;
    try {
      final token = await ref.read(tokenStoreProvider).read();
      if (token == null || token.isEmpty) {
        state = const SessionState(status: SessionStatus.unauthenticated);
        return;
      }
      try {
        final me = await ref.read(authRepositoryProvider).me();
        state = SessionState(
          status: SessionStatus.authenticated,
          user: me.user,
          permissions: me.permissions,
          isSuperAdministrator: me.isSuperAdministrator,
        );
        await refreshDevice();
        await _saveProfile();
      } on ApiException catch (e) {
        if (e.kind == ApiFailureKind.unauthenticated) {
          await ref.read(tokenStoreProvider).clear();
          state = const SessionState(status: SessionStatus.unauthenticated, expiredNotice: true);
        } else if (e.isRetryable && await _restoreSavedProfile()) {
          // No connection, or the server is unavailable, at start-up: continue with the profile saved at the last sign-in so
          // the representative can keep billing from the saved daily data.
        } else {
          // Offline with no saved profile: keep the token, but show the login screen with the error.
          state = SessionState(status: SessionStatus.unauthenticated, deviceError: e.userMessage);
        }
      }
    } finally {
      _restoring = false;
    }
  }

  /// Throws [ApiException] on failure so the login form can show the message.
  Future<void> login(String login, String password) async {
    final repo = ref.read(authRepositoryProvider);
    final result = await repo.login(login, password);
    if (result.token.isEmpty) {
      throw ApiException(kind: ApiFailureKind.server, message: 'The server did not return a token.');
    }
    await ref.read(tokenStoreProvider).save(result.token, result.expiresAt);
    // A different representative on this phone must never see the previous one's customers.
    final saved = asMap((await ref.read(snapshotStoreProvider).loadProfile())?['user']);
    if (saved != null && saved['id'] != result.user.id) {
      await ref.read(snapshotStoreProvider).clear();
      await ref.read(invoiceNumbersProvider).clear();
    }
    state = SessionState(
      status: SessionStatus.authenticated,
      user: result.user,
      permissions: result.permissions,
    );
    await refreshDevice();
    await _saveProfile();
  }

  /// Sets the representative's own password, then reloads the profile (which clears
  /// [SessionState.needsPasswordChange]) and registers the device.
  /// Throws [ApiException] on failure so the form can show the message.
  Future<void> changePassword({required String currentPassword, required String newPassword}) async {
    final repo = ref.read(authRepositoryProvider);
    await repo.changePassword(currentPassword: currentPassword, newPassword: newPassword);
    final me = await repo.me();
    state = state.copyWith(user: me.user, permissions: me.permissions, isSuperAdministrator: me.isSuperAdministrator);
    await refreshDevice();
    await _saveProfile();
  }

  /// Registers (or refreshes) the device to learn its approval status.
  Future<void> refreshDevice() async {
    if (state.status != SessionStatus.authenticated || state.needsPasswordChange) return;
    if (!state.can(Perm.mobileSync)) {
      state = state.copyWith(device: DeviceApproval.notPermitted, clearDeviceError: true);
      return;
    }
    try {
      final reg = await ref.read(authRepositoryProvider).registerDevice();
      state = state.copyWith(device: reg.status, deviceId: reg.deviceId, clearDeviceError: true);
      await _saveProfile();
    } on ApiException catch (e) {
      if (e.kind == ApiFailureKind.unauthenticated) return;
      // No answer from the server is not a refusal: an approved device stays approved, so
      // billing and location tracking keep working. After a restart the approval is only in
      // the saved profile.
      if (e.isRetryable) {
        if (state.deviceActive) return;
        final profile = await _approvedProfile();
        if (state.status != SessionStatus.authenticated) return;
        if (profile != null && asMap(profile['user'])?['id'] == state.user?.id) {
          state = state.copyWith(
              device: DeviceApproval.active, deviceId: asString(profile['device_id']), clearDeviceError: true);
          return;
        }
      }
      state = state.copyWith(device: DeviceApproval.error, deviceError: e.userMessage);
    }
  }

  void continueViewOnly() => state = state.copyWith(viewOnlyAcknowledged: true);

  Future<void> logout() async {
    try {
      await ref.read(authRepositoryProvider).logout();
    } on ApiException {
      // The token is removed locally whatever the server answers.
    }
    await ref.read(tokenStoreProvider).clear();
    await ref.read(snapshotStoreProvider).clear();
    // Reserved invoice numbers carry this representative's code; the next user must not use them.
    await ref.read(invoiceNumbersProvider).clear();
    state = const SessionState(status: SessionStatus.unauthenticated);
  }

  /// Saves who is signed in and whether this device is approved, for start-up without a connection.
  Future<void> _saveProfile() async {
    final s = state;
    if (s.status != SessionStatus.authenticated || s.user == null) return;
    await ref.read(snapshotStoreProvider).saveProfile({
      'user': s.user!.toJson(),
      'permissions': s.permissions.toList(),
      'is_super_administrator': s.isSuperAdministrator,
      'device_active': s.deviceActive,
      'device_id': s.deviceId,
    });
  }

  /// The saved profile, or null when there is none or its device was not approved.
  Future<Map<String, dynamic>?> _approvedProfile() async {
    final profile = await ref.read(snapshotStoreProvider).loadProfile();
    return profile?['device_active'] == true ? profile : null;
  }

  /// Signs in from the saved profile. Only an approved device qualifies. A saved daily
  /// copy is not required: without one billing is unavailable offline, but the app stays signed in
  /// instead of dropping to the login screen.
  Future<bool> _restoreSavedProfile() async {
    final profile = await _approvedProfile();
    final user = asMap(profile?['user']);
    if (profile == null || user == null) return false;
    state = SessionState(
      status: SessionStatus.authenticated,
      user: AppUser.fromJson(user),
      permissions: ((profile['permissions'] as List?) ?? const []).map((e) => e.toString()).toSet(),
      isSuperAdministrator: profile['is_super_administrator'] == true,
      device: DeviceApproval.active,
      deviceId: asString(profile['device_id']),
    );
    return true;
  }

  /// Called by the API client on any 401.
  Future<void> handleUnauthenticated() async {
    if (state.status == SessionStatus.unauthenticated) return;
    await ref.read(tokenStoreProvider).clear();
    state = const SessionState(status: SessionStatus.unauthenticated, expiredNotice: true);
  }
}
