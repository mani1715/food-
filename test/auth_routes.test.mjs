import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const require = createRequire(import.meta.url);
function loadComponent(file, mocks) {
  const source = fs.readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
  const { outputText } = ts.transpileModule(source, { compilerOptions: {
    jsx: ts.JsxEmit.ReactJSX, module: ts.ModuleKind.CommonJS, esModuleInterop: true,
  } });
  const module = { exports: {} };
  new Function('require', 'module', 'exports', outputText)(name => mocks[name] ?? require(name), module, module.exports);
  return module.exports;
}

for (const [label, state, expected] of [
  ['initial session cannot render private content', { authLoading: true, supabaseUser: null }, 'Checking your session'],
  ['refreshing session cannot render private content', { authLoading: true, supabaseUser: { id: 'a' } }, 'Checking your session'],
  ['signed-out visitor returns to requested page after login', { authLoading: false, supabaseUser: null }, '/login?next=%2Forders%3Fstatus%3Dactive'],
  ['authenticated visitor can render protected content', { authLoading: false, supabaseUser: { id: 'a' } }, 'Private content'],
]) {
  test(label, () => {
    const { ProtectedRoute } = loadComponent('src/components/ProtectedRoute.tsx', {
      '../context/AppContext': { useApp: () => state },
      'react-router-dom': {
        useLocation: () => ({ pathname: '/orders', search: '?status=active' }),
        Navigate: ({ to }) => React.createElement('span', null, to),
        Outlet: () => React.createElement('span', null, 'Private content'),
      },
    });
    const html = renderToStaticMarkup(React.createElement(ProtectedRoute));
    assert.ok(html.includes(expected));
    if (state.authLoading || !state.supabaseUser) assert.ok(!html.includes('Private content'));
  });
}

for (const destination of ['https://evil.example', '//evil.example', '/admin', '/checkout', '/orders?status=active']) {
  test(`login return destination is constrained: ${destination}`, () => {
    const { AuthPage } = loadComponent('src/pages/customer/AuthPage.tsx', {
      '../../context/AppContext': { useApp: () => ({ authLoading: false, supabaseUser: { id: 'a' } }) },
      '../../lib/supabase/client': {},
      '../../lib/supabase/auth': {},
      'react-router-dom': {
        useSearchParams: () => [new URLSearchParams({ next: destination })],
        Navigate: ({ to }) => React.createElement('span', null, to),
      },
    });
    const html = renderToStaticMarkup(React.createElement(AuthPage));
    assert.equal(html, `<span>${destination === '/checkout' || destination.startsWith('/orders?') ? destination : '/profile'}</span>`);
  });
}
test('customer profile uses only the current identity and has no sample defaults', () => {
  const { authenticatedProfile, emptyCustomerProfile } = loadComponent('src/lib/customerProfile.ts', {});
  const user = { id: 'new', email: 'new@example.invalid' };
  const empty = authenticatedProfile(user, null);
  assert.equal(empty.avatar, '');
  assert.equal(empty.joinedDate, '');
  assert.equal(empty.email, user.email);
  assert.equal(emptyCustomerProfile.name, '');
  assert.throws(() => authenticatedProfile(user, { id: 'previous' }));
  const own = authenticatedProfile(user, { id: 'new', full_name: 'Test Customer', created_at: '2026-12-01T01:00:00Z' });
  assert.equal(own.name, 'Test Customer');
  assert.equal(own.joinedDate, 'December 2026');
});

test('Hostinger admin renders the staff order and active count, never the open customer session', async () => {
  const row = {
    id: 'qa1', order_number: 'Aishu-qa1', order_status: 'placed', payment_method: 'COD',
    payment_status: 'pending', created_at: '2026-12-15 10:00:00', grand_total: '149.00',
    customer_name: 'Staff visible customer', customer_phone: '9000000000',
    delivery_address_json: { address: 'QA street', city: 'Test', pincode: '520001' },
    order_items: [{ product_name_snapshot: 'Test pickle', product_category: 'Pickles',
      product_id: 'qa', selected_weight: '250g', quantity: 1, unit_price: '100' }],
  };
  const api = { hostingerStoreEnabled: true, storeRequest: async action => {
    assert.equal(action, 'staff-orders');
    return [row];
  } };
  const { fetchAllOrders } = loadComponent('src/lib/supabase/orders.ts', {
    './client': {}, '../hostinger/store': api,
  });
  const orders = await fetchAllOrders(true);
  assert.equal(orders[0].items[0].product.category, 'Pickles');
  const mocks = {
    '../../context/AppContext': { useApp: () => ({
      products: [], orders: [{ orderNumber: 'private-history' }],
      isAdminAuthenticated: true, currentAdminRole: 'admin', currentAdminIdentity: { userId: 'staff1' },
      hasPermission: () => true, hasTabAccess: () => true,
    }) },
    'react-router-dom': { useNavigate: () => () => {}, useSearchParams: () => [new URLSearchParams('tab=orders')] },
    '../../lib/hostinger/store': api,
    '../../components/admin/useStaffOrders': { useStaffOrders: id => {
      assert.equal(id, 'staff1');
      return { orders, refresh: async () => {} };
    } },
    '../../utils/dateFilters': loadComponent('src/utils/dateFilters.ts', {}),
    './OrderPrintInvoiceModal': { OrderPrintInvoiceModal: () => null },
  };
  for (const tab of ['Analytics','Products','Notifications','Banners','Featured','Discounts','Settings','Shipping']) {
    mocks['../../components/admin/' + tab + 'ManagementTab'] = {};
  }
  mocks['../../components/admin/AdminProfileTab'] = {};
  mocks['../../components/admin/AdminLoginModal'] = {};
  mocks['../../components/admin/OrdersManagementTab'] = loadComponent('src/components/admin/OrdersManagementTab.tsx', mocks);
  const { AdminDashboardPage } = loadComponent('src/pages/admin/AdminDashboardPage.tsx', mocks);
  const render = () => renderToStaticMarkup(React.createElement(AdminDashboardPage));
  const html = render();
  for (const label of ['Aishu-qa1', 'Staff visible customer', '9000000000', '1 Orders', 'Refresh orders']) {
    assert.ok(html.includes(label), label);
  }
  assert.ok(!html.includes('private-history'));
  mocks['../../components/admin/useStaffOrders'].useStaffOrders = () => ({ error: 'Permission denied', orders: [] });
  const denied = render();
  assert.match(denied, /Permission denied/);
  assert.doesNotMatch(denied, /private-history|Staff visible customer|0 Orders/);
});
