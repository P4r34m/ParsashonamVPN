import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:google_mobile_ads/google_mobile_ads.dart';
import 'package:freevpn/models/remote_settings.dart';
import 'package:freevpn/services/ads_service.dart';

class _Denied extends Fake implements ConsentInformation {
  bool checked = false;

  @override
  void requestConsentInfoUpdate(ConsentRequestParameters params,
      OnConsentInfoUpdateSuccessListener successListener,
      OnConsentInfoUpdateFailureListener failureListener) {
    successListener();
  }

  @override
  Future<PrivacyOptionsRequirementStatus> getPrivacyOptionsRequirementStatus() async =>
      PrivacyOptionsRequirementStatus.required;

  @override
  Future<bool> canRequestAds() async {
    checked = true;
    return false;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  test('UMP denial leaves all ad formats off and privacy options accessible', () async {
    final original = ConsentInformation.instance;
    final info = _Denied();
    ConsentInformation.instance = info;
    addTearDown(() => ConsentInformation.instance = original);
    const channel = MethodChannel('plugins.flutter.io/google_mobile_ads/ump');
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    var formCalls = 0;
    messenger.setMockMethodCallHandler(channel, (call) async {
      expect(call.method, 'UserMessagingPlatform#loadAndShowConsentFormIfRequired');
      formCalls++;
      return null;
    });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));
    final ads = AdsService();
    await ads.init(RemoteSettings.fromJson({'ads': {'enabled': true, 'rewarded_id': 'example'}}));
    expect(formCalls, 1);
    expect(info.checked, true);
    expect(ads.privacyOptionsRequired, true);
    expect(ads.enabled, false);
    expect(ads.createBanner(), isNull);
    expect(await ads.showRewardedForData('test'), RewardOutcome.unavailable);
    ads.dispose();
  });
}
