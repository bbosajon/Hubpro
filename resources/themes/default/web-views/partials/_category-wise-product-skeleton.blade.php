<section class="home-category-section" aria-hidden="true" data-home-category-skeleton>
    <div class="container rtl pb-0 px-max-sm-0">
        <div class="__shadow-2">
            <div class="__p-20px rounded bg-white overflow-hidden home-category-skeleton">
                <div class="home-category-skeleton__title"></div>
                <div class="home-category-skeleton__cards">
                    @for ($card = 0; $card < 6; $card++)
                        <div class="home-category-skeleton__card"></div>
                    @endfor
                </div>
            </div>
        </div>
    </div>
</section>
