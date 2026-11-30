<?php
use Profit360\Modules\Marketing\SiteController;
use Profit360\Modules\Marketing\View;

/** @var string $csrf @var array $old @var array $errors @var ?string $formError @var bool $sent */
$e = [View::class, 'e'];
$v = fn(string $k) => $e($old[$k] ?? '');
$err = fn(string $k) => isset($errors[$k]) ? '<p class="field-error" id="err-' . $k . '">' . $e($errors[$k]) . '</p>' : '';
$aria = fn(string $k) => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="err-' . $k . '"' : '';
$mail = SiteController::supportEmail();
?>
<section class="page-hero section-dark">
  <div class="container narrow">
    <p class="eyebrow">İletişim</p>
    <h1>Size nasıl yardımcı olabiliriz?</h1>
    <p class="lead">Ürün hakkında sorularınız, ENTERPRISE özel teklif talepleriniz ya da tanıtım görüşmesi için formu doldurun; ekibimiz e-posta ile size dönüş yapar.</p>
  </div>
</section>

<section class="section" aria-labelledby="form-title">
  <div class="container contact-grid">
    <div class="contact-aside">
      <h2>Hızlı bağlantılar</h2>
      <ul class="check-list">
        <li><?= View::partial('partials/icon', ['name' => 'eye']) ?><span>Hemen denemek mi istiyorsunuz? <a href="/ucretsiz-dene">14 gün ücretsiz deneyin</a>.</span></li>
        <li><?= View::partial('partials/icon', ['name' => 'receipt']) ?><span>Kâr hesabı ve vergi soruları için <a href="/sss">SSS</a> sayfasına göz atın.</span></li>
        <li><?= View::partial('partials/icon', ['name' => 'users']) ?><span>Çok sayıda mağaza ya da çoklu firma için konu olarak “ENTERPRISE özel teklif” seçin.</span></li>
      </ul>
      <?php if ($mail): ?><p>E-posta: <a href="mailto:<?= $e($mail) ?>"><?= $e($mail) ?></a></p><?php endif; ?>
    </div>

    <div class="form-card" id="form">
      <h2 id="form-title">İletişim formu</h2>
      <?php if ($sent): ?>
        <div class="alert alert-success" role="status">
          <strong>Mesajınız alındı.</strong> Teşekkür ederiz; en kısa sürede e-posta adresiniz üzerinden size dönüş yapacağız.
        </div>
      <?php endif; ?>
      <?php if ($formError): ?>
        <div class="alert alert-error" role="alert"><?= $e($formError) ?></div>
      <?php endif; ?>
      <form method="post" action="/iletisim#form" novalidate>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="hp-field" aria-hidden="true">
          <label for="f-website">Web siteniz (boş bırakın)</label>
          <input type="text" id="f-website" name="<?= SiteController::HONEYPOT ?>" tabindex="-1" autocomplete="off">
        </div>
        <div class="form-row">
          <div class="field">
            <label for="f-name">Ad soyad <span class="req" aria-hidden="true">*</span></label>
            <input type="text" id="f-name" name="name" required maxlength="160" autocomplete="name" value="<?= $v('name') ?>"<?= $aria('name') ?>>
            <?= $err('name') ?>
          </div>
          <div class="field">
            <label for="f-email">E-posta <span class="req" aria-hidden="true">*</span></label>
            <input type="email" id="f-email" name="email" required maxlength="190" autocomplete="email" inputmode="email" value="<?= $v('email') ?>"<?= $aria('email') ?>>
            <?= $err('email') ?>
          </div>
        </div>
        <div class="form-row">
          <div class="field">
            <label for="f-phone">Telefon <span class="opt">(isteğe bağlı)</span></label>
            <input type="tel" id="f-phone" name="phone" maxlength="30" autocomplete="tel" value="<?= $v('phone') ?>"<?= $aria('phone') ?>>
            <?= $err('phone') ?>
          </div>
          <div class="field">
            <label for="f-company">Firma <span class="opt">(isteğe bağlı)</span></label>
            <input type="text" id="f-company" name="company" maxlength="200" autocomplete="organization" value="<?= $v('company') ?>"<?= $aria('company') ?>>
            <?= $err('company') ?>
          </div>
        </div>
        <div class="field">
          <label for="f-kind">Konu <span class="req" aria-hidden="true">*</span></label>
          <select id="f-kind" name="kind"<?= $aria('kind') ?>>
            <?php foreach (SiteController::CONTACT_KINDS as $k => $label): ?>
            <option value="<?= $e($k) ?>"<?= ($old['kind'] ?? '') === $k ? ' selected' : '' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?= $err('kind') ?>
        </div>
        <div class="field">
          <label for="f-message">Mesajınız <span class="req" aria-hidden="true">*</span></label>
          <textarea id="f-message" name="message" rows="6" required minlength="10" maxlength="5000"<?= $aria('message') ?>><?= $v('message') ?></textarea>
          <?= $err('message') ?>
        </div>
        <div class="field field-check">
          <input type="checkbox" id="f-kvkk" name="kvkk" value="1"<?= ($old['kvkk'] ?? '') === '1' ? ' checked' : '' ?><?= $aria('kvkk') ?>>
          <label for="f-kvkk"><a href="/kvkk-aydinlatma-metni" target="_blank" rel="noopener">KVKK Aydınlatma Metni</a>’ni okudum; iletişim talebimin yanıtlanması amacıyla bilgilerimin işleneceğini biliyorum.</label>
          <?= $err('kvkk') ?>
        </div>
        <p class="form-note"><span aria-hidden="true">*</span> işaretli alanlar zorunludur.</p>
        <button type="submit" class="btn btn-primary btn-lg">Mesajı gönder</button>
      </form>
    </div>
  </div>
</section>
