<?php
declare(strict_types=1);

function orion_contact_services(): array
{
    return [
        [
            'title' => '1Bataan',
            'lines' => [
                'Command Center',
                '24/7',
                'Landline: (047)613-8888',
                '(047)613-8855',
                'Smart: (+63)919-914-96232',
                'Globe: (+63)927-605-6991',
            ],
        ],
        [
            'title' => 'Orion Rescue',
            'lines' => [
                'Sun: (+63)932-239-4031',
            ],
        ],
        [
            'title' => 'Orion Fire Station',
            'lines' => [
                'Landline: (047)275-3731',
                'Smart: (+63)950-682-4019',
                'Globe: (+63)956-054-5834',
            ],
        ],
        [
            'title' => 'Orion PNP',
            'lines' => [
                'Landline: (047)636-1995',
                'Smart: (+63)998-598-5365',
                'Globe: (+63)977-013-2144',
            ],
        ],
    ];
}

function orion_render_contact_modal(): void
{
    $services = orion_contact_services();
    ?>
    <section id="contact-modal" class="contact-modal" hidden aria-hidden="true">
        <button type="button" class="contact-modal-backdrop" data-contact-close aria-label="Close dialog"></button>
        <article class="contact-modal-panel" role="dialog" aria-modal="true" aria-labelledby="contact-modal-title">
            <button type="button" class="contact-modal-close" data-contact-close aria-label="Close">&times;</button>
            <header class="contact-modal-header">
                <h3 id="contact-modal-title">Contact Us</h3>
                <p>Emergency and municipal hotlines for Orion, Bataan</p>
            </header>
            <div class="contact-modal-body">
                <?php foreach ($services as $service): ?>
                    <article class="contact-card">
                        <h4><?= htmlspecialchars($service['title'], ENT_QUOTES, 'UTF-8'); ?></h4>
                        <?php foreach ($service['lines'] as $line): ?>
                            <p><?= htmlspecialchars($line, ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endforeach; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </article>
    </section>
    <?php
}
