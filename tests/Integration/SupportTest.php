<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

/** Destek talepleri: firma tarafı, izolasyon, super admin yanıtı. */
final class SupportTest extends ApiTestCase
{
    use CommercialHelpers;

    public function testTicketsAreCompanyScopedAndAdminCanReply(): void
    {
        $a = $this->browser(); $this->register($a, 'a@support.test', 'Destek A');
        $b = $this->browser(); $this->register($b, 'b@support.test', 'Destek B');
        [$st, $t] = $this->call($a, 'POST', '/api/v1/support/tickets', ['subject' => 'Komisyon farkı', 'message' => 'Trendyol komisyonu beklenenden yüksek görünüyor.']);
        $this->assertSame(200, $st, json_encode($t, JSON_UNESCAPED_UNICODE));
        $id = (int)$t['id'];
        [$st] = $this->call($a, 'POST', "/api/v1/support/tickets/$id/messages", ['body' => 'Ek bilgi: sipariş TY-1']);
        $this->assertSame(200, $st);
        [$st, $msgs] = $this->call($a, 'GET', "/api/v1/support/tickets/$id/messages");
        $this->assertCount(2, $msgs['data']);
        // başka firma göremez / yazamaz
        [$st] = $this->call($b, 'GET', "/api/v1/support/tickets/$id");
        $this->assertSame(404, $st);
        [$st] = $this->call($b, 'POST', "/api/v1/support/tickets/$id/messages", ['body' => 'x']);
        $this->assertSame(404, $st);
        [, $list] = $this->call($b, 'GET', '/api/v1/support/tickets');
        $this->assertCount(0, $list['data']);

        $sa = $this->superadmin('sa@support.test');
        [$st, $all] = $this->call($sa, 'GET', '/api/v1/admin/tickets', ['status' => 'open']);
        $this->assertSame(200, $st);
        $this->assertContains($id, array_map('intval', array_column($all['data'], 'id')));
        [$st, $tk] = $this->call($sa, 'POST', "/api/v1/admin/tickets/$id/messages", ['body' => 'İnceliyoruz, destek erişimi verebilir misiniz?']);
        $this->assertSame(200, $st);
        $this->assertSame('pending', $tk['status']);
        $this->assertSame('staff', end($tk['messages'])['author_type']);
        [$st] = $this->call($a, 'POST', "/api/v1/support/tickets/$id/close");
        $this->assertSame(200, $st);
        // izleyici de talep açabilir ama erişim izni veremez
        [, $inv] = $this->call($a, 'POST', '/api/v1/invitations', ['email' => 'v@support.test', 'role' => 'admin']);
        $v = $this->browser();
        $this->call($v, 'POST', '/api/v1/invitations/accept', ['token' => $inv['token'], 'name' => 'Yönetici', 'password' => 'GucluSifre456']);
        [$st] = $this->call($v, 'POST', '/api/v1/support/tickets', ['subject' => 'Soru', 'message' => 'Rapor nasıl alınır?']);
        $this->assertSame(200, $st);
        [$st] = $this->call($v, 'POST', '/api/v1/support/access-grants', ['hours' => 24, 'reason' => 'Destek için']);
        $this->assertSame(403, $st, 'yalnız firma sahibi destek erişimi verir');
    }
}
