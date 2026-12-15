<?php
/**
 * AI Assistant workspace (Phase 15).
 *
 * $configured  — whether an OpenAI API key is present server-side.
 * $model       — the configured model name.
 */
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h1 class="h5 mb-1 text-primary"><i class="bi bi-stars me-2"></i>Pharvio Assistant</h1>
                <p class="text-muted small mb-0">
                    Ask about your stock, expiry dates, sales, purchases and customer balances.
                    Answers are generated on the server from your live pharmacy data and respect your role permissions.
                </p>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <?php if ($configured): ?>
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center gap-2">
                    <span class="text-success"><i class="bi bi-check-circle-fill fs-4"></i></span>
                    <div>
                        <div class="fw-semibold small">Assistant online</div>
                        <div class="text-muted small">Model: <?= e($model ?? 'gpt-4o-mini') ?></div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="card border-0 shadow-sm h-100 bg-warning-subtle">
                <div class="card-body d-flex align-items-center gap-2">
                    <span class="text-warning-emphasis"><i class="bi bi-info-circle-fill fs-4"></i></span>
                    <div class="small">
                        <div class="fw-semibold">Not configured</div>
                        <div class="text-muted">Add the OpenAI service key to the server-side <code>.env</code> file and set <code>AI_ENABLED=true</code>.</div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <!-- Chat messages -->
        <div class="ai-chat" id="aiChat"></div>

        <!-- Quick prompts -->
        <div class="px-3 pb-2 d-flex flex-wrap gap-2 border-top pt-2" id="aiQuickPrompts">
            <button type="button" class="btn btn-sm btn-outline-pharvio" data-ai-prompt="Give me a quick summary of our current stock levels.">Stock summary</button>
            <button type="button" class="btn btn-sm btn-outline-pharvio" data-ai-prompt="Which medicines are low on stock or out of stock right now?">Low / out of stock</button>
            <button type="button" class="btn btn-sm btn-outline-pharvio" data-ai-prompt="Which batches are expiring soon or already expired?">Expiry analysis</button>
            <button type="button" class="btn btn-sm btn-outline-pharvio" data-ai-prompt="How were today's and this month's sales and profit?">Sales snapshot</button>
            <button type="button" class="btn btn-sm btn-outline-pharvio" data-ai-prompt="What are our outstanding supplier and customer balances?">Balances</button>
        </div>

        <!-- Composer -->
        <form id="aiForm" class="border-top p-3 <?= $configured ? '' : 'd-none' ?>" autocomplete="off">
            <div class="input-group">
                <textarea id="aiInput" class="form-control ai-input" rows="1" required maxlength="2000"
                          placeholder="Ask anything about your pharmacy…"></textarea>
                <button class="btn btn-pharvio ai-send" type="submit" id="aiSendBtn">
                    <i class="bi bi-send-fill me-1"></i>Send
                </button>
            </div>
            <div class="small text-muted mt-1"><i class="bi bi-shield-lock me-1"></i>Your data stays with your pharmacy servers; only the reply is shown here.</div>
        </form>
    </div>
</div>