<section class="flash-deal-dark-support home-category-section" aria-hidden="true" data-home-category-skeleton>
    <div class="container">
        <div class="card">
            <div class="card-body home-category-skeleton">
                <div class="border-bottom mb-30 pb-3">
                    <div class="home-category-skeleton__title"></div>
                </div>
                <div class="home-category-skeleton__cards">
                    @for ($card = 0; $card < 8; $card++)
                        <div class="home-category-skeleton__card">
                            <div class="home-category-skeleton__image"></div>
                            <div class="home-category-skeleton__line"></div>
                            <div class="home-category-skeleton__line home-category-skeleton__line--short"></div>
                        </div>
                    @endfor
                </div>
            </div>
        </div>
    </div>
</section>
