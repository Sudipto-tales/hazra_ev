import '../../core/config/tracking_config.dart';
import '../../core/utils/polyline.dart';
import '../models/models.dart';

/// JSON → model. The mirror of `website/api/support/Present.php`.
///
/// Kept out of the model classes on purpose: `lib/data/models/` is pure data
/// with no serialisation and no Flutter imports, and it stays that way. If the
/// wire shape drifts, exactly one file changes.
///
/// Conventions the API guarantees (API plan §1):
///   * timestamps  ISO-8601 UTC with a trailing `Z` → parsed, then `.toLocal()`
///   * durations   integer seconds
///   * distances   kilometres, double
///   * enums       the Dart enum's own `name` (camelCase)
///   * money       free text, never a number — `dealValue` / `paymentReceived`
class Wire {
  const Wire._();

  // ------------------------------------------------------------- primitives

  static T _enum<T extends Enum>(List<T> values, Object? raw, T fallback) {
    if (raw is! String) return fallback;
    for (final T value in values) {
      if (value.name == raw) return value;
    }
    return fallback;
  }

  /// Enum lookup that accepts both the camelCase the envelope convention
  /// (§1) promises and the snake_case the `activity` enum is written in
  /// (§3.14) — `location_unavailable` and `locationUnavailable` resolve to the
  /// same value. Cheaper than finding out in the field which of the two the
  /// server's `Present` layer actually emits for a field nobody has served
  /// yet.
  static T? _enumLoose<T extends Enum>(List<T> values, Object? raw) {
    if (raw is! String || raw.isEmpty) return null;
    final String key = raw.replaceAll('_', '').toLowerCase();
    for (final T value in values) {
      if (value.name.toLowerCase() == key) return value;
    }
    return null;
  }

  static DateTime? dateOrNull(Object? raw) {
    if (raw is! String || raw.isEmpty) return null;
    return DateTime.tryParse(raw)?.toLocal();
  }

  static DateTime date(Object? raw, [DateTime? fallback]) =>
      dateOrNull(raw) ?? fallback ?? DateTime.now();

  static Duration duration(Object? raw) =>
      Duration(seconds: (raw as num?)?.toInt() ?? 0);

  static Duration? durationOrNull(Object? raw) =>
      raw == null ? null : Duration(seconds: (raw as num).toInt());

  static double dbl(Object? raw) => (raw as num?)?.toDouble() ?? 0;

  static int integer(Object? raw) => (raw as num?)?.toInt() ?? 0;

  /// Like [integer] but falls back to [fallback] when the field is absent or
  /// null. Used for config knobs a server on an older `version` may not send,
  /// so a missing field resolves to the local default rather than `0`.
  static int integerOr(Object? raw, int fallback) =>
      (raw as num?)?.toInt() ?? fallback;

  /// [dbl]'s fallback form, for the v9 config knobs a v7 server omits. A
  /// missing key must resolve to the local default, never to `0` — a `0`
  /// movement threshold or a `0`-second timer is a behaviour change dressed up
  /// as a parse.
  static double dblOr(Object? raw, double fallback) =>
      (raw as num?)?.toDouble() ?? fallback;

  /// `null` preserved as `null`. Used for `headingDeg`, where `0` means due
  /// north and absent means unknown (§3.11) — and for out-of-range garbage,
  /// which is also unknown rather than clamped.
  static double? dblOrNull(Object? raw) {
    if (raw is! num) return null;
    final double value = raw.toDouble();
    if (value.isNaN || value < 0 || value >= 360) return null;
    return value;
  }

  static bool boolean(Object? raw) => raw == true;

  /// [boolean], plus the integer/string spellings a DB flag takes when it
  /// reaches JSON without a cast. Only used where a false negative hides
  /// something an admin must see (route tuple `isMocked`).
  static bool _truthy(Object? raw) => raw == true || raw == 1 || raw == '1';

  static String str(Object? raw) => raw as String? ?? '';

  static String? strOrNull(Object? raw) {
    final String? value = raw as String?;
    return value == null || value.isEmpty ? null : value;
  }

  static List<Map<String, dynamic>> maps(Object? raw) {
    if (raw is! List) return const <Map<String, dynamic>>[];
    return raw
        .whereType<Map<dynamic, dynamic>>()
        .map((Map<dynamic, dynamic> e) => Map<String, dynamic>.from(e))
        .toList();
  }

  static List<String> strings(Object? raw) {
    if (raw is! List) return const <String>[];
    return raw.whereType<String>().toList();
  }

  // ---------------------------------------------------------------- identity

  static Employee employee(Map<String, dynamic> j) => Employee(
        id: str(j['id']),
        employeeCode: str(j['employeeCode']),
        accountStatus: j['accountStatus'] as String? ?? 'active',
        name: str(j['name']),
        designation: str(j['designation']),
        department: str(j['department']),
        email: str(j['email']),
        phone: str(j['phone']),
        avatarUrl: str(j['avatarUrl']),
        bannerUrl: str(j['bannerUrl']),
        joinedOn: date(j['joinedOn']),
        // Rendered server-side from the manager id now; the raw
        // `reportingToId` also rides along for when the UI stops using a string.
        reportingTo: str(j['reportingTo']),
        region: str(j['region']),
        bloodGroup: str(j['bloodGroup']),
        address: str(j['address']),
        // Absent on a roster row; present on the principal. Defaults false.
        mustChangePassword: boolean(j['mustChangePassword']),
      );

  static AdminUser admin(Map<String, dynamic> j) => AdminUser(
        id: str(j['id']),
        adminCode: str(j['adminCode']),
        name: str(j['name']),
        role: str(j['role']),
        email: str(j['email']),
        phone: str(j['phone']),
        avatarUrl: str(j['avatarUrl']),
        region: str(j['region']),
      );

  static TrackingConfig config(Map<String, dynamic> j) => TrackingConfig(
        locationIntervalSeconds: integer(j['locationIntervalSeconds']),
        // version 8: server-driven; a v7 server omits it → local default (10).
        distanceFilterMetres: integerOr(
          j['distanceFilterMetres'],
          TrackingConfig.defaults.distanceFilterMetres,
        ),
        minAccuracyMetres: dbl(j['minAccuracyMetres']),
        // The universal distance engine (036): server-driven measurement rule,
        // mirrored so live device distance matches what the server reconciles
        // to. A pre-036 server omits them → local defaults (15 m, factor 1).
        minStepMetres: dblOr(
          j['minStepMetres'],
          TrackingConfig.defaults.minStepMetres,
        ),
        accuracyStepFactor: dblOr(
          j['accuracyStepFactor'],
          TrackingConfig.defaults.accuracyStepFactor,
        ),
        stopRadiusMetres: dbl(j['stopRadiusMetres']),
        stopThresholdMinutes: integer(j['stopThresholdMinutes']),
        longStopThresholdMinutes: integer(j['longStopThresholdMinutes']),
        movementSpeedThresholdKmh: dbl(j['movementSpeedThresholdKmh']),
        // version 9: server-driven; a v7/v8 server omits it → local default
        // (3 km/h). The lower edge keeps its own name and meaning.
        movementExitSpeedKmh: dblOr(
          j['movementExitSpeedKmh'],
          TrackingConfig.defaults.movementExitSpeedKmh,
        ),
        maxJumpKmh: dbl(j['maxJumpKmh']),
        offlineThresholdMinutes: integer(j['offlineThresholdMinutes']),
        locationUnavailableThresholdMinutes:
            integer(j['locationUnavailableThresholdMinutes']),
        syncBatchSize: integer(j['syncBatchSize']),
        // version 8: server-driven; a v7 server omits it → local default (300).
        syncIntervalSeconds: integerOr(
          j['syncIntervalSeconds'],
          TrackingConfig.defaults.syncIntervalSeconds,
        ),
        // version 9: server-driven; a v7 server omits it → local default (15).
        liveSyncIntervalSeconds: integerOr(
          j['liveSyncIntervalSeconds'],
          TrackingConfig.defaults.liveSyncIntervalSeconds,
        ),
      );

  static Map<String, dynamic> configToJson(TrackingConfig c) =>
      <String, dynamic>{
        'locationIntervalSeconds': c.locationIntervalSeconds,
        'distanceFilterMetres': c.distanceFilterMetres,
        'minAccuracyMetres': c.minAccuracyMetres,
        'minStepMetres': c.minStepMetres,
        'accuracyStepFactor': c.accuracyStepFactor,
        'stopRadiusMetres': c.stopRadiusMetres,
        'stopThresholdMinutes': c.stopThresholdMinutes,
        'longStopThresholdMinutes': c.longStopThresholdMinutes,
        'movementSpeedThresholdKmh': c.movementSpeedThresholdKmh,
        'movementExitSpeedKmh': c.movementExitSpeedKmh,
        'maxJumpKmh': c.maxJumpKmh,
        'offlineThresholdMinutes': c.offlineThresholdMinutes,
        'locationUnavailableThresholdMinutes':
            c.locationUnavailableThresholdMinutes,
        'syncBatchSize': c.syncBatchSize,
        'syncIntervalSeconds': c.syncIntervalSeconds,
        'liveSyncIntervalSeconds': c.liveSyncIntervalSeconds,
      };

  // -------------------------------------------------------------- aggregates

  static DaySummary daySummary(Map<String, dynamic>? j) {
    if (j == null) return DaySummary.empty;

    return DaySummary(
      joiningTime: dateOrNull(j['joiningTime']),
      endTime: dateOrNull(j['endTime']),
      workedDuration: duration(j['workedDuration']),
      sessionCount: integer(j['sessionCount']),
      distanceKm: dbl(j['distanceKm']),
      companiesVisited: integer(j['companiesVisited']),
      reportsSubmitted: integer(j['reportsSubmitted']),
      stopDuration: duration(j['stopDuration']),
      longestStop: duration(j['longestStop']),
    );
  }

  /// The API nests the nine DaySummary fields under `summary` (API plan §3.5);
  /// the Dart `Attendance` is flat, so this is where the two shapes meet.
  static Attendance attendance(Map<String, dynamic> j) {
    final Map<String, dynamic> s =
        Map<String, dynamic>.from((j['summary'] as Map?) ?? <String, dynamic>{});

    return Attendance(
      id: str(j['id']),
      date: date(j['date']),
      status: _enum(AttendanceStatus.values, j['status'], AttendanceStatus.noData),
      joiningTime: dateOrNull(s['joiningTime']),
      endTime: dateOrNull(s['endTime']),
      sessionCount: integer(s['sessionCount']),
      workedDuration: duration(s['workedDuration']),
      distanceKm: dbl(s['distanceKm']),
      companiesVisited: integer(s['companiesVisited']),
      reportsSubmitted: integer(s['reportsSubmitted']),
      stopDuration: duration(s['stopDuration']),
      longestStop: duration(s['longestStop']),
    );
  }

  /// `GET /admin/holidays` row — `{date, name, recurrence}`. The server has
  /// already projected `date` onto the requested year, so it is a plain day.
  static Holiday holiday(Map<String, dynamic> j) => Holiday(
        date: date(j['date']),
        name: str(j['name']),
        recurrence: HolidayRecurrenceX.fromWire(strOrNull(j['recurrence'])),
      );

  /// `GET/PUT /admin/weekend-days` → `{weekendDays:[int]}` (ISO 1=Mon..7=Sun).
  /// Out-of-range or non-integer values are dropped rather than trusted.
  static List<int> weekendDays(Map<String, dynamic> j) {
    final Object? raw = j['weekendDays'];
    if (raw is! List) return const <int>[];
    final List<int> out = <int>[];
    for (final Object? value in raw) {
      if (value is num && value == value.toInt()) {
        final int day = value.toInt();
        if (day >= 1 && day <= 7 && !out.contains(day)) out.add(day);
      }
    }
    out.sort();
    return out;
  }

  // -------------------------------------------------------- sessions & fixes

  static WorkSession session(Map<String, dynamic> j) => WorkSession(
        id: str(j['id']),
        index: integer(j['index']),
        startTime: date(j['startTime']),
        endTime: dateOrNull(j['endTime']),
        distanceKm: dbl(j['distanceKm']),
        locationPoints: integer(j['locationPoints']),
        startLatitude: dbl(j['startLatitude']),
        startLongitude: dbl(j['startLongitude']),
        endReason: j['endReason'] == null
            ? null
            : _enum(
                SessionEndReason.values,
                j['endReason'],
                SessionEndReason.manual,
              ),
        // Additive (§3.11 isMocked): absent on older servers, which is 0.
        mockedFixCount: integer(j['mockedFixCount']),
      );

  static LocationLog? fixOrNull(Object? raw) {
    if (raw is! Map) return null;
    return fix(Map<String, dynamic>.from(raw));
  }

  static LocationLog fix(Map<String, dynamic> j) => LocationLog(
        id: str(j['id']),
        sessionId: str(j['sessionId']),
        latitude: dbl(j['latitude']),
        longitude: dbl(j['longitude']),
        accuracy: dbl(j['accuracy']),
        speedKmh: dbl(j['speedKmh']),
        recordedAt: date(j['recordedAt']),
        // The server only ever reports synced; queued/failed are device state.
        syncState: _enum(SyncState.values, j['syncState'], SyncState.synced),
        // Absent on every server below the §3.11 heading work, and absent is
        // the same as null: unknown, not north.
        headingDeg: dblOrNull(j['headingDeg']),
      );

  static StopRecord stop(Map<String, dynamic> j) => StopRecord(
        id: str(j['id']),
        sessionId: str(j['sessionId']),
        arrival: date(j['arrival']),
        departure: dateOrNull(j['departure']),
        latitude: dbl(j['latitude']),
        longitude: dbl(j['longitude']),
        radiusMetres: dbl(j['radiusMetres']),
        visitId: strOrNull(j['visitId']),
      );

  static CompanyVisit visit(Map<String, dynamic> j) => CompanyVisit(
        id: str(j['id']),
        sessionId: str(j['sessionId']),
        companyId: str(j['companyId']),
        branchId: strOrNull(j['branchId']),
        stopId: strOrNull(j['stopId']),
        arrival: date(j['arrival']),
        departure: dateOrNull(j['departure']),
        latitude: dbl(j['latitude']),
        longitude: dbl(j['longitude']),
        status: _enum(VisitStatus.values, j['status'], VisitStatus.unassigned),
        reportIds: strings(j['reportIds']),
        dealReference: strOrNull(j['dealReference']),
      );

  static SyncSnapshot sync(Map<String, dynamic>? j) => SyncSnapshot(
        queued: integer(j?['queued']),
        failed: integer(j?['failed']),
        lastSyncedAt: dateOrNull(j?['lastSyncedAt']),
        isOnline: j?['isOnline'] as bool? ?? true,
      );

  // ----------------------------------------------------------------- reports

  static ProductSaleLine saleLine(Map<String, dynamic> j) => ProductSaleLine(
        productId: str(j['productId']),
        productName: str(j['productName']),
        category: _enum(
          ProductCategory.values,
          j['category'],
          ProductCategory.others,
        ),
        colorName: str(j['colorName']),
        colorArgb: integer(j['colorArgb']),
        units: integer(j['units']),
        // Catalogue photograph for this product + colour, resolved server-side
        // at read time. Null on a server too old to send it, which is why
        // every render site falls back to the painted artwork.
        imageUrl: strOrNull(j['imageUrl']),
      );

  static VisitReport report(Map<String, dynamic> j) => VisitReport(
        id: str(j['id']),
        companyName: str(j['companyName']),
        branchName: strOrNull(j['branchName']),
        companyId: strOrNull(j['companyId']),
        branchId: strOrNull(j['branchId']),
        visitId: strOrNull(j['visitId']),
        sessionId: str(j['sessionId']),
        title: str(j['title']),
        body: str(j['body']),
        imageCount: integer(j['imageCount']),
        submittedAt: date(j['submittedAt']),
        latitude: dbl(j['latitude']),
        longitude: dbl(j['longitude']),
        status: _enum(ReportStatus.values, j['status'], ReportStatus.submitted),
        // Free text, exactly as the seller typed it.
        dealValue: strOrNull(j['dealValue']),
        followUpOn: dateOrNull(j['followUpOn']),
        sales: maps(j['sales']).map(saleLine).toList(),
        paymentReceived: strOrNull(j['paymentReceived']),
        // `containsKey`, not a null check: the server sends the key only under
        // `?include=images`, and absent ("you did not ask") has to stay
        // distinguishable from `[]` ("this report has no photos"). Collapsing
        // them is what made the detail page render empty slots forever.
        images: j.containsKey('images')
            ? maps(j['images']).map(reportImage).toList()
            : null,
      );

  static ReportImage reportImage(Map<String, dynamic> j) => ReportImage(
        id: str(j['id']),
        reportId: str(j['reportId']),
        url: str(j['url']),
        thumbnailUrl: strOrNull(j['thumbnailUrl']),
        width: j['width'] == null ? null : integer(j['width']),
        height: j['height'] == null ? null : integer(j['height']),
        bytes: j['bytes'] == null ? null : integer(j['bytes']),
        capturedAt: dateOrNull(j['capturedAt']),
        latitude: j['latitude'] == null ? null : dbl(j['latitude']),
        longitude: j['longitude'] == null ? null : dbl(j['longitude']),
      );

  static ReportReview review(Map<String, dynamic> j) => ReportReview(
        reportId: str(j['reportId']),
        decision:
            _enum(ReviewDecision.values, j['decision'], ReviewDecision.pending),
        note: strOrNull(j['note']),
        reviewedBy: strOrNull(j['reviewedBy']),
        reviewedAt: dateOrNull(j['reviewedAt']),
      );

  /// `?include=employee,review` turns each row into an envelope rather than a
  /// bare report — the report model carries no owner, so the join lives here.
  static ReportInboxItem inboxItem(Map<String, dynamic> j) {
    final Map<String, dynamic> r =
        Map<String, dynamic>.from(j['report'] as Map);

    return ReportInboxItem(
      report: report(r),
      employee: employee(
        Map<String, dynamic>.from(
          (j['employee'] as Map?) ?? <String, dynamic>{'name': '', 'id': ''},
        ),
      ),
      review: j['review'] == null
          ? ReportReview.pending(str(r['id']))
          : review(Map<String, dynamic>.from(j['review'] as Map)),
      companyName: str(j['companyName'] ?? r['companyName']),
      branchName: strOrNull(j['branchName'] ?? r['branchName']),
    );
  }

  // --------------------------------------------------------------- customers

  static Company company(Map<String, dynamic> j) => Company(
        id: str(j['id']),
        name: str(j['name']),
        category: str(j['category']),
        branches: maps(j['branches']).map(branch).toList(),
      );

  static Branch branch(Map<String, dynamic> j) => Branch(
        id: str(j['id']),
        name: str(j['name']),
        address: str(j['address']),
        latitude: dbl(j['latitude']),
        longitude: dbl(j['longitude']),
      );

  // --------------------------------------------------------------- catalogue

  static Product product(Map<String, dynamic> j) {
    final List<ProductColor> colors = maps(
      j['colors'],
    ).map(productColor).toList();

    return Product(
      id: str(j['id']),
      category: _enum(
        ProductCategory.values,
        j['category'],
        ProductCategory.others,
      ),
      brand: str(j['brand']),
      name: str(j['name']),
      modelCode: str(j['modelCode']),
      rating: dbl(j['rating']),
      warrantyYears: integer(j['warrantyYears']),
      warrantyNote: str(j['warrantyNote']),
      rangeKm: integer(j['rangeKm']),
      topSpeedKmph: integer(j['topSpeedKmph']),
      chargingTime: str(j['chargingTime']),
      batteryCapacity: str(j['batteryCapacity']),
      motorPower: str(j['motorPower']),
      loadCapacityKg: integer(j['loadCapacityKg']),
      // Product.colorByName reads colors.first, so an empty set would crash the
      // detail sheet. The API requires at least one colour on create; this is
      // the guard for older rows.
      colors: colors.isEmpty
          ? const <ProductColor>[
              ProductColor(name: 'Default', argb: 0xFF9E9E9E),
            ]
          : colors,
      highlights: strings(j['highlights']),
      listedAt: dateOrNull(j['listedAt']),
      slug: str(j['slug']),
      heroImage: str(j['heroImage']),
      isFeatured: j['isFeatured'] as bool? ?? false,
      featuredOrder: integer(j['featuredOrder']),
      active: j['active'] as bool? ?? true,
      defaultColorId: j['defaultColorId'] as String?,
      pageContent: j['pageContent'] is Map
          ? Map<String, dynamic>.from(j['pageContent'] as Map)
          : <String, dynamic>{},
      featureCards: maps(j['featureCards'])
          .map(
            (c) => ProductFeatureCard(
              id: str(c['id']),
              title: str(c['title']),
              description: str(c['description']),
              image: str(c['image']),
              alt: str(c['alt']),
              colorId: str(c['color_id']),
              visible: c['visible'] as bool? ?? true,
              legacyCrop: c['legacy_crop'] as bool? ?? false,
            ),
          )
          .toList(),
    );
  }

  static ProductColor productColor(Map<String, dynamic> j) => ProductColor(
        id: j['id'] as String?,
        position: integer(j['position']),
        name: str(j['name']),
        argb: integer(j['argb']),
        imageUrls: strings(j['imageUrls']),
        inStock: j['inStock'] as bool? ?? true,
      );

  static Map<String, dynamic> productDraftToJson(ProductDraft d) =>
      <String, dynamic>{
        'category': d.category.name,
        'brand': d.brand,
        'name': d.name,
        'modelCode': d.modelCode,
        'rating': d.rating,
        'warrantyYears': d.warrantyYears,
        'warrantyNote': d.warrantyNote,
        'rangeKm': d.rangeKm,
        'topSpeedKmph': d.topSpeedKmph,
        'chargingTime': d.chargingTime,
        'batteryCapacity': d.batteryCapacity,
        'motorPower': d.motorPower,
        'loadCapacityKg': d.loadCapacityKg,
        'highlights': d.highlights,
        'slug': d.slug,
        'heroImage': d.heroImage,
        'isFeatured': d.isFeatured,
        'featuredOrder': d.featuredOrder,
        if (d.active != null) 'active': d.active,
        if (d.defaultColorId != null) 'defaultColorId': d.defaultColorId,
        'pageContent': d.pageContent,
        'featureCards': d.featureCards
            .map(
              (c) => <String, dynamic>{
                'id': c.id,
                'title': c.title,
                'description': c.description,
                'image': c.image,
                'alt': c.alt,
                'color_id': c.colorId,
                'visible': c.visible,
                'legacy_crop': c.legacyCrop,
              },
            )
            .toList(),
        'colors': d.colors
            .asMap()
            .entries
            .map(
              (e) => <String, dynamic>{
                if (e.value.id != null) 'id': e.value.id,
                'position': e.key,
                'name': e.value.name,
                'argb': e.value.argb,
                'inStock': e.value.inStock,
                'imageUrls': e.value.imageUrls,
              },
            )
            .toList(),
      };

  static Map<String, dynamic> employeeDraftToJson(EmployeeDraft d) =>
      <String, dynamic>{
        'name': d.name,
        'employeeCode': d.employeeCode,
        'designation': d.designation,
        // '' is a real value here: department and region are optional free text.
        'department': d.department,
        'region': d.region,
        'email': d.email,
        'phone': d.phone,
        'reportingTo': d.reportingTo,
        'joinedOn': d.joinedOn.toIso8601String().split('T').first,
        'bloodGroup': d.bloodGroup,
        'address': d.address,
        // Omitted entirely when blank, which is what tells the server to
        // generate one. Sending '' would be a password eight characters short.
        if (d.password != null && d.password!.isNotEmpty) 'password': d.password,
      };

  // ------------------------------------------------------- timeline and feed

  static ActivityEvent activity(Map<String, dynamic> j) => ActivityEvent(
        id: str(j['id']),
        type: _enum(ActivityType.values, j['type'], ActivityType.trackingIssue),
        time: date(j['time']),
        endTime: dateOrNull(j['endTime']),
        title: str(j['title']),
        subtitle: strOrNull(j['subtitle']),
        companyName: strOrNull(j['companyName']),
        branchName: strOrNull(j['branchName']),
        duration: durationOrNull(j['duration']),
        reportId: strOrNull(j['reportId']),
        visitId: strOrNull(j['visitId']),
        isAlert: boolean(j['isAlert']),
      );

  static AppNotification notification(Map<String, dynamic> j) => AppNotification(
        id: str(j['id']),
        kind: _enum(
          NotificationKind.values,
          j['kind'],
          NotificationKind.announcement,
        ),
        title: str(j['title']),
        message: str(j['message']),
        createdAt: date(j['createdAt']),
        read: boolean(j['read']),
        productId: strOrNull(j['productId']),
        reportId: strOrNull(j['reportId']),
      );

  // --------------------------------------------------------- day close-out

  static List<DayFeedbackTag> feedbackTags(Object? raw) {
    if (raw is! List) return const <DayFeedbackTag>[];
    final List<DayFeedbackTag> out = <DayFeedbackTag>[];
    for (final Object? item in raw) {
      for (final DayFeedbackTag tag in DayFeedbackTag.values) {
        if (tag.name == item) out.add(tag);
      }
    }
    return out;
  }

  static DayCloseout? dayCloseoutOrNull(Object? raw) {
    if (raw is! Map) return null;
    return dayCloseout(Map<String, dynamic>.from(raw));
  }

  static DayCloseout dayCloseout(Map<String, dynamic> j) => DayCloseout(
        id: str(j['id']),
        date: date(j['date']),
        submittedAt: date(j['submittedAt']),
        declaredDistanceKm: dbl(j['declaredDistanceKm']),
        declaredVisits: integer(j['declaredVisits']),
        measuredDistanceKm: dbl(j['measuredDistanceKm']),
        measuredVisits: integer(j['measuredVisits']),
        rating: integer(j['rating']),
        tags: feedbackTags(j['tags']),
        feedback: strOrNull(j['feedback']),
      );

  // ------------------------------------------------------------ screen views

  static HomeSnapshot homeSnapshot(Map<String, dynamic> j) => HomeSnapshot(
        status: _enum(WorkStatus.values, j['status'], WorkStatus.notStarted),
        movement:
            _enum(MovementStatus.values, j['movement'], MovementStatus.unknown),
        locationHealth:
            _enum(LocationHealth.values, j['locationHealth'], LocationHealth.ok),
        sessions: maps(j['sessions']).map(session).toList(),
        summary: daySummary(
          j['summary'] == null
              ? null
              : Map<String, dynamic>.from(j['summary'] as Map),
        ),
        activity: maps(j['activity']).map(activity).toList(),
        visits: maps(j['visits']).map(visit).toList(),
        stops: maps(j['stops']).map(stop).toList(),
        lastFix: fixOrNull(j['lastFix']),
        sync: sync(
          j['sync'] == null
              ? null
              : Map<String, dynamic>.from(j['sync'] as Map),
        ),
        dayState: _enum(DayState.values, j['dayState'], DayState.open),
        closeout: dayCloseoutOrNull(j['closeout']),
        // Additive: absent on a server that predates the binary-attendance
        // work, in which case it reads false and the 409 race path is the only
        // guard. See `HomeSnapshot.isNonWorkingDay`.
        isNonWorkingDay: boolean(j['nonWorkingDay']),
      );

  static EmployeeDay employeeDay(Map<String, dynamic> j, Employee fallback) =>
      EmployeeDay(
        employee: j['employee'] == null
            ? fallback
            : employee(Map<String, dynamic>.from(j['employee'] as Map)),
        date: date(j['date']),
        attendance: j['attendance'] == null
            ? null
            : attendance(Map<String, dynamic>.from(j['attendance'] as Map)),
        status: _enum(WorkStatus.values, j['status'], WorkStatus.notStarted),
        movement:
            _enum(MovementStatus.values, j['movement'], MovementStatus.unknown),
        sessions: maps(j['sessions']).map(session).toList(),
        stops: maps(j['stops']).map(stop).toList(),
        visits: maps(j['visits']).map(visit).toList(),
        reports: maps(j['reports']).map(report).toList(),
        activity: maps(j['activity']).map(activity).toList(),
        summary: daySummary(
          j['summary'] == null
              ? null
              : Map<String, dynamic>.from(j['summary'] as Map),
        ),
        lastFix: fixOrNull(j['lastFix']),
        dayState: _enum(DayState.values, j['dayState'], DayState.open),
        closeout: dayCloseoutOrNull(j['closeout']),
      );

  static TeamMember teamMember(Map<String, dynamic> j) => TeamMember(
        employee: employee(Map<String, dynamic>.from(j['employee'] as Map)),
        status: _enum(WorkStatus.values, j['status'], WorkStatus.notStarted),
        movement:
            _enum(MovementStatus.values, j['movement'], MovementStatus.unknown),
        locationHealth:
            _enum(LocationHealth.values, j['locationHealth'], LocationHealth.ok),
        summary: daySummary(
          j['summary'] == null
              ? null
              : Map<String, dynamic>.from(j['summary'] as Map),
        ),
        attendanceStatus: _enum(
          AttendanceStatus.values,
          j['attendanceStatus'],
          AttendanceStatus.noData,
        ),
        active: j['active'] as bool? ?? true,
        // §3.14. Null on a server below config version 9 — the map degrades to
        // a neutral glyph rather than deriving its own.
        activity: _enumLoose(ActivityState.values, j['activity']),
        lastFix: fixOrNull(j['lastFix']),
        activeSince: dateOrNull(j['activeSince']),
        openStopDuration: durationOrNull(j['openStopDuration']),
        openStopCompanyId: strOrNull(j['openStopCompanyId']),
      );

  /// The dashboard aggregate rides in `meta.totals` of the same call that
  /// returns the roster — there is no separate /dashboard route.
  static TeamOverview teamOverview(
    List<TeamMember> members,
    Map<String, dynamic> meta,
  ) {
    final Map<String, dynamic> t = Map<String, dynamic>.from(
      (meta['totals'] as Map?) ?? <String, dynamic>{},
    );

    return TeamOverview(
      date: date(meta['date']),
      members: members,
      totalDistanceKm: dbl(t['totalDistanceKm']),
      totalVisits: integer(t['totalVisits']),
      totalReports: integer(t['totalReports']),
      presentCount: integer(t['presentCount']),
      absentCount: integer(t['absentCount']),
      workingCount: integer(t['workingCount']),
      idleCount: integer(t['idleCount']),
      offlineCount: integer(t['offlineCount']),
      pendingReviewCount: integer(t['pendingReviewCount']),
      longStopCount: integer(t['longStopCount']),
      headcount: integer(t['headcount']),
      attendancePercent: dbl(t['attendancePercent']),
    );
  }

  /// `POST /tracking/watch` (§3.11). Admin only, and absent from every server
  /// below the watch work — a 404 is handled by the caller, not here.
  static LiveWatch liveWatch(Map<String, dynamic> j) => LiveWatch(
        ttlSeconds: integerOr(j['ttlSeconds'], 120),
        watchedUntil: dateOrNull(j['watchedUntil']),
        watching: maps(j['watching'])
            .map((Map<String, dynamic> w) => WatchedEmployee(
                  employeeId: str(w['employeeId']),
                  watchingUntil: dateOrNull(w['watchingUntil']),
                  extended: boolean(w['extended']),
                ))
            .toList(growable: false),
        rejected: maps(j['rejected'])
            .map((Map<String, dynamic> r) => RejectedWatch(
                  employeeId: str(r['employeeId']),
                  reason: str(r['reason']),
                ))
            .toList(growable: false),
      );

  /// `points` arrive as flat `[lat, lng, t, acc, spd, sessionIdx, heading,
  /// isMocked]` tuples —
  /// roughly a 4x saving over objects on the largest payload in the system.
  /// `sessionIdx` is the session's 1-based `index`, so it is resolved back to
  /// the session id here; `RouteTrack.segments` groups on that id to keep a
  /// break from drawing a phantom straight line.
  static RouteTrack routeTrack(Map<String, dynamic> j) {
    final List<WorkSession> sessions =
        maps(j['sessions']).map(session).toList();

    final Map<int, String> sessionIdByIndex = <int, String>{
      for (final WorkSession s in sessions) s.index: s.id,
    };

    final String employeeId = str(j['employeeId']);
    final List<LocationLog> points = <LocationLog>[];
    final List<dynamic> raw = (j['points'] as List<dynamic>?) ?? <dynamic>[];

    for (int i = 0; i < raw.length; i++) {
      final dynamic tuple = raw[i];
      if (tuple is! List || tuple.length < 3) continue;

      final int seq = tuple.length > 5 ? (tuple[5] as num).toInt() : 1;

      points.add(
        LocationLog(
          // The tuple carries no id — the route only needs a stable key.
          id: '$employeeId#$i',
          sessionId: sessionIdByIndex[seq] ?? 'session-$seq',
          latitude: (tuple[0] as num).toDouble(),
          longitude: (tuple[1] as num).toDouble(),
          accuracy: tuple.length > 3 ? (tuple[3] as num).toDouble() : 0,
          speedKmh: tuple.length > 4 ? (tuple[4] as num).toDouble() : 0,
          recordedAt: DateTime.fromMillisecondsSinceEpoch(
            (tuple[2] as num).toInt() * 1000,
            isUtc: true,
          ).toLocal(),
          syncState: SyncState.synced,
          // Slot 6, additive and nullable (§3.7/§3.11). A 6-element tuple is
          // still a complete fix and still means what it always meant, so
          // "absent" and "present but null" resolve the same way: unknown.
          headingDeg: tuple.length > 6 ? dblOrNull(tuple[6]) : null,
          // Slot 7, additive (§3.7/§3.11): the OS flagged this fix as coming
          // from a mock-location provider. Absent (a 6- or 7-element tuple
          // from an older server) and `null` both mean false. The contract is
          // a JSON bool; `1`/`"1"` are also read as true so an uncast tinyint
          // can never silently hide fake GPS from the admin.
          isMocked: tuple.length > 7 && _truthy(tuple[7]),
        ),
      );
    }

    return RouteTrack(
      employeeId: employeeId,
      date: date(j['date']),
      points: points,
      sessions: sessions,
      stops: maps(j['stops']).map(stop).toList(),
      visits: maps(j['visits']).map(visit).toList(),
      totalDistanceKm: dbl(j['totalDistanceKm']),
      matched: matchedRoute(j['matched']),
    );
  }

  /// Road-matched geometry, decoded from the polyline6 the server sends.
  ///
  /// This is the decoding boundary on purpose: the models layer stays free of
  /// wire formats, so `MatchedSegment` holds coordinates rather than a string
  /// nobody downstream could read.
  ///
  /// Null in, null out — the field is absent for today's route, when the client
  /// asked for `snap=0`, and whenever the matcher was unavailable.
  static MatchedRoute? matchedRoute(dynamic raw) {
    if (raw is! Map<String, dynamic>) return null;

    final List<MatchedSegment> segments = <MatchedSegment>[];

    for (final Map<String, dynamic> s in maps(raw['segments'])) {
      final String encoded = str(s['polyline']);
      if (encoded.isEmpty) continue;

      final List<GeoPoint> points = PolylineCodec.decode(encoded)
          .map((List<double> p) => GeoPoint(p[0], p[1]))
          .toList(growable: false);

      if (points.length < 2) continue;

      segments.add(
        MatchedSegment(
          // seq is 1-based; a missing one means the single-session case.
          sessionIndex: integer(s['seq']) == 0 ? 1 : integer(s['seq']),
          points: points,
          distanceKm: dbl(s['distanceKm']),
          matched: boolean(s['matched']),
          confidence: dbl(s['confidence']),
          ratio: s['ratio'] == null ? null : dbl(s['ratio']),
        ),
      );
    }

    if (segments.isEmpty) return null;

    return MatchedRoute(
      engine: str(raw['engine']),
      profile: str(raw['profile']),
      status: str(raw['status']),
      confidence: dbl(raw['confidence']),
      distanceKm: dbl(raw['distanceKm']),
      segments: segments,
    );
  }

  // ------------------------------------------------------------- statistics

  static DailyMetric dailyMetric(Map<String, dynamic> j) => DailyMetric(
        date: date(j['date']),
        value: dbl(j['value']),
        secondaryValue: integer(j['secondaryValue']),
      );

  static PeriodStatistics periodStatistics(Map<String, dynamic> j) =>
      PeriodStatistics(
        rangeLabel: str(j['rangeLabel']),
        averageJoiningTime: date(j['averageJoiningTime']),
        averageWorkedDuration: duration(j['averageWorkedDuration']),
        averageDistanceKm: dbl(j['averageDistanceKm']),
        totalDistanceKm: dbl(j['totalDistanceKm']),
        averageVisitsPerDay: dbl(j['averageVisitsPerDay']),
        totalVisits: integer(j['totalVisits']),
        totalReports: integer(j['totalReports']),
        averageReportsPerDay: dbl(j['averageReportsPerDay']),
        workingDays: integer(j['workingDays']),
        presentDays: integer(j['presentDays']),
        absentDays: integer(j['absentDays']),
        attendancePercent: dbl(j['attendancePercent']),
        dailyDistance: maps(j['dailyDistance']).map(dailyMetric).toList(),
      );

  static EmployeeMetric employeeMetric(Map<String, dynamic> j) => EmployeeMetric(
        employeeId: str(j['employeeId']),
        name: str(j['name']),
        initials: str(j['initials']),
        distanceKm: dbl(j['distanceKm']),
        visits: integer(j['visits']),
        reports: integer(j['reports']),
        presentDays: integer(j['presentDays']),
        absentDays: integer(j['absentDays']),
        attendancePercent: dbl(j['attendancePercent']),
        averageWorkedDuration: duration(j['averageWorkedDuration']),
      );

  static TeamStatistics teamStatistics(Map<String, dynamic> j) => TeamStatistics(
        rangeLabel: str(j['rangeLabel']),
        perEmployee: maps(j['perEmployee']).map(employeeMetric).toList(),
        totalDistanceKm: dbl(j['totalDistanceKm']),
        totalVisits: integer(j['totalVisits']),
        totalReports: integer(j['totalReports']),
        averageDistanceKm: dbl(j['averageDistanceKm']),
        averageWorkedDuration: duration(j['averageWorkedDuration']),
        attendancePercent: dbl(j['attendancePercent']),
        workingDays: integer(j['workingDays']),
        dailyDistance: maps(j['dailyDistance']).map(dailyMetric).toList(),
      );

  /// `format=grid` pivots server-side and keys cells by `yyyymmdd`, so the
  /// client does no date arithmetic. JSON object keys are strings, hence the
  /// parse back to the int key `TeamAttendanceRow.byDayKey` expects.
  static TeamAttendanceGrid attendanceGrid(Map<String, dynamic> j) {
    final List<DateTime> days = strings(j['days'])
        .map((String d) => DateTime.parse(d))
        .toList();

    return TeamAttendanceGrid(
      month: days.isEmpty ? DateTime.now() : days.first,
      days: days,
      rows: maps(j['rows']).map(attendanceRow).toList(),
    );
  }

  static TeamAttendanceRow attendanceRow(Map<String, dynamic> j) {
    final Map<int, AttendanceStatus> byDayKey = <int, AttendanceStatus>{};
    final Map<String, dynamic> raw = Map<String, dynamic>.from(
      (j['byDayKey'] as Map?) ?? <String, dynamic>{},
    );

    raw.forEach((String key, dynamic value) {
      final int? day = int.tryParse(key);
      if (day == null) return;
      byDayKey[day] =
          _enum(AttendanceStatus.values, value, AttendanceStatus.noData);
    });

    return TeamAttendanceRow(
      employee: employee(Map<String, dynamic>.from(j['employee'] as Map)),
      byDayKey: byDayKey,
      presentDays: integer(j['presentDays']),
      absentDays: integer(j['absentDays']),
      partialDays: integer(j['partialDays']),
      attendancePercent: dbl(j['attendancePercent']),
    );
  }

  /// `?date=` and `?month=` take plain calendar days — never an instant.
  static String day(DateTime d) =>
      '${d.year.toString().padLeft(4, '0')}-'
      '${d.month.toString().padLeft(2, '0')}-'
      '${d.day.toString().padLeft(2, '0')}';

  static String month(DateTime d) =>
      '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}';
}
