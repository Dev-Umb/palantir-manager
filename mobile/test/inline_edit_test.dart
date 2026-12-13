import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:palantir_mobile/api.dart';
import 'package:palantir_mobile/customer_fields.dart';
import 'package:palantir_mobile/projects.dart';
import 'package:palantir_mobile/ui.dart';

import 'business_flow_test.dart' show TestApi, useBusinessPhone;

class ContactApi extends TestApi {
  bool failWrite = false, conflict = false, readOnlyCustomer = false;
  bool withoutCustomer = false, manageCustomers = true;
  List<String> unlinkedContactIds = const [];
  final requests = <Map<String, dynamic>>[];
  @override
  Future<Map<String, dynamic>> page(
    String path, {
    String? component,
    List<String>? only,
  }) => get(path);
  @override
  Future<Map<String, dynamic>> get(String path) async {
    if (path.startsWith('/relation-options')) {
      return {
        'items': [
          {'id': 'contact-2', 'label': '新联系人'},
        ],
      };
    }
    final result = await super.get(path);
    if (path.startsWith('/objects/project')) {
      result['can'] = {'update': true, 'manage_customers': manageCustomers};
      (result['currentObject'] as Map)['fields'] = [
        {'key': 'name', 'label': '项目名称', 'type': 'text'},
        {'key': 'customer_id', 'label': '客户', 'type': 'relation'},
        {
          'key': 'customer_contact_ids',
          'label': '联系人',
          'type': 'multirelation',
        },
        {'key': 'informed_user_ids', 'label': '知会人员', 'type': 'multiaccount'},
      ];
      result['relationOptions'] = {
        'customer_id': {
          'items': [
            {'id': 'c2', 'label': '新客户'},
          ],
        },
        'informed_user_ids': {
          'items': [
            {'id': 'u1', 'label': '张经理'},
            {'id': 'u2', 'label': '李经理'},
          ],
        },
      };
      if (!Uri.parse(path).queryParameters.containsKey('record')) {
        result['selectedRecord'] = null;
        return result;
      }
      final r = result['selectedRecord'] as Map<String, dynamic>;
      if (withoutCustomer) {
        r['payload'] = <String, dynamic>{
          ...mapOf(r['payload']),
          'customer_id': null,
          'customer_contact_ids': unlinkedContactIds,
        };
        return result;
      }
      r['customer'] = {
        'id': 'c1',
        'name': '样例客户',
        'address': '武汉',
        'level': 'A',
        'customer_nature': '私企',
        'can_update': !readOnlyCustomer,
      };
      r['contacts'] = [
        {'id': 'contact-1', 'name': '原联系人', 'phone': '13800000000'},
      ];
      (r['payload'] as Map)['customer_id'] = 'c1';
      (r['payload'] as Map)['customer_contact_ids'] = ['contact-1'];
      (r['payload'] as Map)['informed_user_ids'] = ['u1'];
    }
    return result;
  }

  @override
  Future<Map<String, dynamic>> send(
    String path,
    Map<String, dynamic> body, {
    String method = 'POST',
  }) async {
    requests.add({'path': path, 'body': jsonDecode(jsonEncode(body))});
    if (path.endsWith('/preview')) {
      if (body['name'] == '') throw ApiFailure('请填写客户名称。');
      return {
        'conflicts': conflict
            ? [
                {'label': '客户地址', 'current': '武汉', 'submitted': '新地址'},
              ]
            : [],
      };
    }
    if (failWrite) throw ApiFailure('保存失败，输入已保留');
    return {
      'record': {'id': 'p1'},
    };
  }
}

class RouteCounter extends NavigatorObserver {
  final pages = <Route<dynamic>>[];
  int maximum = 0;
  @override
  void didPush(Route<dynamic> route, Route<dynamic>? previousRoute) {
    pages.add(route);
    if (pages.length > maximum) maximum = pages.length;
  }

  @override
  void didPop(Route<dynamic> route, Route<dynamic>? previousRoute) =>
      pages.remove(route);
  @override
  void didRemove(Route<dynamic> route, Route<dynamic>? previousRoute) =>
      pages.remove(route);
}

Future<void> editor(
  WidgetTester tester,
  ContactApi api, {
  RouteCounter? observer,
}) async {
  useBusinessPhone(tester);
  addTearDown(api.dispose);
  await tester.pumpWidget(
    MaterialApp(
      theme: appTheme(),
      navigatorObservers: observer == null ? [] : [observer],
      home: ProjectEditor(api: api, id: 'p1'),
    ),
  );
  await tester.pumpAndSettle();
}

class YearApi extends ContactApi {
  String firstDate = '2016';
  @override
  Future<Map<String, dynamic>> get(String path) async {
    final result = await super.get(path);
    if (path.startsWith('/objects/project')) {
      result['currentObject'] = {
        'fields': <Map<String, dynamic>>[
          {
            'key': 'first_shipment_date',
            'label': '首次发货日期',
            'type': 'date',
            'allow_year': true,
          },
          {'key': 'last_shipment_date', 'label': '末次发货日期', 'type': 'date'},
        ],
      };
      final payload = (result['selectedRecord'] as Map)['payload'] as Map;
      payload['first_shipment_date'] = firstDate;
      payload['last_shipment_date'] = '2022-06-01';
    }
    return result;
  }
}

void main() {
  testWidgets('new project can leave customer blank without a preview', (
    tester,
  ) async {
    useBusinessPhone(tester);
    final api = ContactApi();
    addTearDown(api.dispose);
    await tester.pumpWidget(
      MaterialApp(theme: appTheme(), home: const Scaffold()),
    );
    final saved = Navigator.of(tester.element(find.byType(Scaffold)))
        .push(MaterialPageRoute<bool>(builder: (_) => ProjectEditor(api: api)));
    await tester.pumpAndSettle();
    await tester.enterText(find.widgetWithText(TextField, '项目名称'), '无客户项目');
    await tester.tap(find.text('客户联系人').first);
    await tester.pumpAndSettle();
    expect(find.text('客户名称 *'), findsNothing);
    await tester.enterText(find.widgetWithText(TextFormField, '客户名称'), '   ');
    await tester.tap(find.text('保存修改'));
    await tester.pumpAndSettle();
    expect(api.requests.single['path'], '/objects/project');
    expect(find.byType(ProjectEditor), findsNothing);
    expect(await saved, isTrue);
    final payload = mapOf(mapOf(api.requests.single['body'])['payload']);
    expect(payload['name'], '无客户项目');
    expect(payload.containsKey('customer_profile'), isFalse);
    expect(payload['customer_id'], isNull);
    expect(payload['customer_contact_ids'], isEmpty);
  });

  testWidgets(
    'editing only the project skips stale links when opened without a customer',
    (tester) async {
      final api = ContactApi()
        ..withoutCustomer = true
        ..unlinkedContactIds = ['old-contact']
        ..failWrite = true;
      await editor(tester, api);
      await tester.enterText(find.widgetWithText(TextField, '项目名称'), '更新项目名称');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests.single['path'], '/records/p1');
      final payload = mapOf(mapOf(api.requests.single['body'])['payload']);
      expect(payload['name'], '更新项目名称');
      expect(payload['unpaid_amount'], -50000);
      for (final key in [
        'customer_id',
        'customer_contact_ids',
        'customer_profile',
      ]) {
        expect(payload.containsKey(key), isFalse, reason: key);
      }
    },
  );

  testWidgets(
    'relation-only edits keep selected customer and contact and allow explicit clearing',
    (tester) async {
      final api = ContactApi()
        ..withoutCustomer = true
        ..manageCustomers = false
        ..failWrite = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      expect(find.byType(ProjectCustomerFields), findsNothing);
      Future<void> toggle(String field, String option) async {
        final picker = find.byKey(ValueKey('relation-$field'));
        await tester.ensureVisible(picker);
        await tester.pumpAndSettle();
        await tester.tap(picker);
        await tester.pumpAndSettle();
        final tile = find.widgetWithText(CheckboxListTile, option);
        await tester.ensureVisible(tile);
        await tester.pumpAndSettle();
        await tester.tap(tile);
        await tester.pumpAndSettle();
      }

      await toggle('客户', '新客户');
      await toggle('联系人', '新联系人');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      final selected = mapOf(mapOf(api.requests.single['body'])['payload']);
      expect(selected['customer_id'], 'c2');
      expect(selected['customer_contact_ids'], ['contact-2']);
      expect(selected.containsKey('customer_profile'), isFalse);
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      await toggle('客户', '新客户');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests, hasLength(2));
      final cleared = mapOf(mapOf(api.requests.last['body'])['payload']);
      expect(cleared.containsKey('customer_id'), isTrue);
      expect(cleared['customer_id'], isNull);
      expect(cleared['customer_contact_ids'], isEmpty);
    },
  );

  testWidgets(
    'clearing a linked customer removes only the project links without a preview',
    (tester) async {
      final api = ContactApi()..failWrite = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      expect(find.text('原联系人'), findsWidgets);
      await tester.tap(find.text('清空项目客户'));
      await tester.pumpAndSettle();
      expect(find.text('样例客户'), findsNothing);
      expect(find.text('武汉'), findsNothing);
      expect(find.text('原联系人'), findsNothing);
      expect(find.byKey(const ValueKey('relation-选择已有联系人')), findsNothing);
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests.single['path'], '/records/p1');
      final payload = mapOf(mapOf(api.requests.single['body'])['payload']);
      expect(payload.containsKey('customer_profile'), isFalse);
      expect(payload.containsKey('customer_id'), isTrue);
      expect(payload['customer_id'], isNull);
      expect(payload['customer_contact_ids'], isEmpty);
      expect(payload['unpaid_amount'], -50000);
      expect(find.text('原联系人'), findsNothing);
    },
  );

  testWidgets(
    'partial customer data still requires a name and keeps the draft',
    (tester) async {
      final api = ContactApi()..withoutCustomer = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      await tester.enterText(find.widgetWithText(TextFormField, '客户地址'), '武汉');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests.single['path'], '/project-customer-profile/preview');
      expect(find.text('请填写客户名称。'), findsWidgets);
      expect(find.text('武汉'), findsOneWidget);
    },
  );

  testWidgets('project detail only links to a real customer', (tester) async {
    useBusinessPhone(tester);
    final api = ContactApi();
    addTearDown(api.dispose);
    for (final absent in [false, true]) {
      api.withoutCustomer = absent;
      await tester.pumpWidget(
        MaterialApp(
          home: ProjectDetail(key: ValueKey(absent), api: api, id: 'p1'),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('客户与联系人'), findsOneWidget);
      expect(find.text('查看客户与电话 →'), absent ? findsNothing : findsOneWidget);
    }
  });

  test('empty draft rows are blank while populated contact fields require a customer', () {
    expect(
      hasProjectCustomerDetails({
        'contacts': [
          {'name': ' ', 'phone': ''},
        ],
      }),
      isFalse,
    );
    for (final field in ['id', 'name', 'phone']) {
      expect(
        hasProjectCustomerDetails({
          'contacts': [
            {field: 'x'},
          ],
        }),
        isTrue,
      );
    }
    for (final field in ['customer_id', 'level', 'customer_nature']) {
      expect(hasProjectCustomerDetails({field: 'x'}), isTrue);
    }
  });

  testWidgets(
    'year edit preserves raw precision, full dates and draft on save failure',
    (tester) async {
      final api = YearApi()..failWrite = true;
      await editor(tester, api);
      final input = find.widgetWithText(TextField, '首次发货日期');
      expect(tester.widget<TextField>(input).controller?.text, '2016');
      await tester.enterText(input, '2022');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      final payload = mapOf(mapOf(api.requests.last['body'])['payload']);
      expect(payload['first_shipment_date'], '2022');
      expect(payload['last_shipment_date'], '2022-06-01');
      expect(find.text('2022'), findsOneWidget);
      expect(find.text('保存失败，输入已保留'), findsNWidgets(2));
    },
  );

  testWidgets(
    'informed people select inline with matching input decoration and no route',
    (tester) async {
      final api = ContactApi(), observer = RouteCounter();
      await editor(tester, api, observer: observer);
      await tester.tap(find.byKey(const ValueKey('relation-知会人员')));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(CheckboxListTile, '李经理'));
      await tester.pumpAndSettle();
      expect(observer.maximum, 1);
      expect(find.text('张经理、李经理'), findsOneWidget);
      expect(find.byType(InputDecorator), findsWidgets);
      api.failWrite = true;
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      final payload = mapOf(mapOf(api.requests.last['body'])['payload']);
      expect(payload['informed_user_ids'], ['u1', 'u2']);
      expect(payload['customer_id'], 'c1');
      expect(payload['customer_contact_ids'], ['contact-1']);
    },
  );

  testWidgets(
    'edit and add contacts in the project, retain rows and money after failed save',
    (tester) async {
      final api = ContactApi()..failWrite = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      final existing = find.widgetWithText(TextFormField, '联系人姓名 *').first;
      await tester.ensureVisible(existing);
      await tester.pumpAndSettle();
      await tester.enterText(existing, '修改后的联系人');
      await tester.ensureVisible(find.text('添加联系人'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('添加联系人'));
      await tester.pumpAndSettle();
      final added = find.widgetWithText(TextFormField, '联系人姓名 *').last;
      await tester.ensureVisible(added);
      await tester.pumpAndSettle();
      await tester.enterText(added, '新增联系人');
      final phone = find.widgetWithText(TextFormField, '手机号').last;
      await tester.ensureVisible(phone);
      await tester.pumpAndSettle();
      await tester.enterText(phone, '13900000000');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests.first['path'], '/project-customer-profile/preview');
      final payload = mapOf(mapOf(api.requests.last['body'])['payload']);
      expect(payload['unpaid_amount'], -50000);
      expect(payload['customer_profile']['contacts'], [
        {'id': 'contact-1', 'name': '修改后的联系人', 'phone': '13800000000'},
        {'id': null, 'name': '新增联系人', 'phone': '13900000000'},
      ]);
      expect(find.text('新增联系人'), findsOneWidget);
      expect(find.text('保存失败，输入已保留'), findsOneWidget);
    },
  );

  testWidgets(
    'customer conflicts stay inline and do not save without confirmation',
    (tester) async {
      final api = ContactApi()..conflict = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      await tester.enterText(find.widgetWithText(TextFormField, '客户地址'), '新地址');
      await tester.tap(find.text('保存修改'));
      await tester.pumpAndSettle();
      expect(api.requests.length, 1);
      expect(find.text('客户资料存在冲突'), findsOneWidget);
      await tester.ensureVisible(find.text('取消，继续编辑'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('取消，继续编辑'));
      await tester.pumpAndSettle();
      expect(api.requests.length, 1);
      expect(find.text('新地址'), findsOneWidget);
    },
  );

  testWidgets(
    'read-only customer keeps contact association but disallows edits and new contacts',
    (tester) async {
      final api = ContactApi()..readOnlyCustomer = true;
      await editor(tester, api);
      await tester.tap(find.text('客户联系人').first);
      await tester.pumpAndSettle();
      expect(find.text('添加联系人'), findsNothing);
      expect(find.byKey(const ValueKey('relation-选择已有联系人')), findsOneWidget);
      final contact = find.widgetWithText(TextFormField, '联系人姓名 *');
      final input = find.descendant(
        of: contact,
        matching: find.byType(TextField),
      );
      expect(tester.widget<TextField>(input).readOnly, true);
    },
  );

  test('contact payload excludes local row keys and does not discard invalid blank rows', () {
    final body = customerProfilePayload({
      'customer_id': 'c1',
      'name': ' 客户 ',
      'contacts': [
        {'id': null, '_key': 'local-1', 'name': '', 'phone': '123'},
      ],
    });
    expect(body['name'], '客户');
    expect(body['contacts'], [
      {'id': null, 'name': '', 'phone': '123'},
    ]);
    expect(body['overwrite_confirmed'], false);
  });

  testWidgets(
    'cross-module project links restart a shallow flow and editor back keeps its parent',
    (tester) async {
      useBusinessPhone(tester);
      final observer = RouteCounter(), api = ContactApi();
      addTearDown(api.dispose);
      await tester.pumpWidget(
        MaterialApp(
          navigatorObservers: [observer],
          home: Builder(
            builder: (context) => Scaffold(
              body: TextButton(
                onPressed: () => push(
                  context,
                  Builder(
                    builder: (context) => Scaffold(
                      body: TextButton(
                        onPressed: () => openFlow(
                          context,
                          ProjectDetail(api: api, id: 'p1'),
                        ),
                        child: const Text('查看关联项目'),
                      ),
                    ),
                  ),
                ),
                child: const Text('通知入口'),
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.text('通知入口'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('查看关联项目'));
      await tester.pumpAndSettle();
      expect(observer.pages.length, 2);
      final context = tester.element(find.byType(ProjectDetail));
      push(context, ProjectEditor(api: api, id: 'p1'));
      await tester.pumpAndSettle();
      expect(observer.pages.length, 3);
      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(find.byType(ProjectDetail), findsOneWidget);
    },
  );
}
