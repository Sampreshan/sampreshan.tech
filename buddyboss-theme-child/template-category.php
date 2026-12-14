<?php
/**
 * Template: Category / Cause page
 *
 * @package SampreShan_Child
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

wp_enqueue_style(
    'sampreshan-pages',
    get_stylesheet_directory_uri() . '/assets/css/pages.css',
    array( 'sampreshan-icon-system' ),
    SAMPRESHAN_CHILD_VERSION
);
get_header();
$page_id    = get_queried_object_id();
$cause_slug = sp_cause_page_term_slug( get_post_field( 'post_name', $page_id ) );
$paged      = max( 1, (int) get_query_var( 'paged' ) );
$guides     = array(
    'temple-preservation' => array(
        'icon'    => 'mandir',
        'intro'   => __( 'A damaged step, a blocked entrance or a fading inscription can change how people experience a temple. Use this category to ask for the care of a particular temple or a feature of its grounds.', 'sampreshan-child' ),
        'heading' => __( 'Describe the place that needs care', 'sampreshan-child' ),
        'detail'  => __( 'Give the temple name and locality. Explain what visitors or caretakers have observed and how it affects worship, access or the building itself. Ask the people responsible for one clear action, such as arranging an inspection or repairing an entrance.', 'sampreshan-child' ),
    ),
    'cultural-heritage' => array(
        'icon'    => 'pothi',
        'intro'   => __( 'A family of musicians, a group of storytellers or the keepers of a manuscript may hold a tradition that few others know. Raise a petition here when a community wants help passing that heritage on.', 'sampreshan-child' ),
        'heading' => __( 'Identify what the community wants to preserve', 'sampreshan-child' ),
        'detail'  => __( 'Name the practice, object or gathering and the place it belongs to. Describe what its keepers need, such as a venue for teaching a local art or materials to store a manuscript. Say who can provide that support and how it will be used.', 'sampreshan-child' ),
    ),
    'religious-education' => array(
        'icon'    => 'vedagranth',
        'intro'   => __( 'Use this category for proposals that help people study and teach Sanatana Dharma. A petition might ask a library to stock a text, a centre to host a class or a community to support a study group.', 'sampreshan-child' ),
        'heading' => __( 'Explain what learners need', 'sampreshan-child' ),
        'detail'  => __( 'Identify the learners, the subject they want to study and the barrier they face. If a class already meets, describe its setting and the materials it needs. Make a specific request that a teacher, institution or local organiser can act on.', 'sampreshan-child' ),
    ),
    'environmental' => array(
        'icon'    => 'peepal',
        'intro'   => __( 'Raise a concern about the care of rivers, ghats, trees or shared spaces used by the community. A useful environmental petition connects a specific place with a practical change.', 'sampreshan-child' ),
        'heading' => __( 'Make the location and the request clear', 'sampreshan-child' ),
        'detail'  => __( 'Name the waterway, street or landmark and describe what you observed there. If litter regularly collects near a ghat, for example, explain where it gathers and ask the responsible body for a collection point or a regular pickup.', 'sampreshan-child' ),
    ),
    'community-welfare' => array(
        'icon'    => 'seva',
        'intro'   => __( 'Raise a local need that people can address together, such as access to a community hall, drinking water at a gathering or support for an existing meal service.', 'sampreshan-child' ),
        'heading' => __( 'Show how the change would help', 'sampreshan-child' ),
        'detail'  => __( 'Describe the everyday difficulty, the people affected and the service or group that could help. For a community kitchen, that might mean asking for a dependable collection point for donated supplies. Keep private information about individual families out of the petition.', 'sampreshan-child' ),
    ),
);
$guide = $guides[ $cause_slug ] ?? array(
    'icon'    => 'petition',
    'intro'   => __( 'Browse petitions for this cause or raise an issue that your community can help address.', 'sampreshan-child' ),
    'heading' => __( 'Prepare your petition', 'sampreshan-child' ),
    'detail'  => __( 'Describe what you have observed, who is affected and the change you seek. Identify the person or organisation that can act on the request.', 'sampreshan-child' ),
);
$intro = has_excerpt( $page_id ) ? get_the_excerpt( $page_id ) : $guide['intro'];
?>
<main id="main" class="sp-page sp-page--cause" aria-labelledby="sp-cause-title">
    <header class="sp-page__hero">
        <?php sp_icon_auto( $guide['icon'], 'sp-icon--2xl sp-page__hero-icon', '' ); ?>
        <h1 class="sp-page__hero-title" id="sp-cause-title"><?php echo esc_html( get_the_title( $page_id ) ); ?></h1>
        <p class="sp-page__hero-sub"><?php echo esc_html( $intro ); ?></p>
    </header>

    <div class="sp-page__body">
        <section class="sp-page__card" aria-labelledby="sp-cause-petitions-h">
            <h2 class="sp-page__section-title" id="sp-cause-petitions-h"><?php sp_icon_auto( 'petition', 'sp-icon--md sp-icon--saffron', '' ); ?> <?php esc_html_e( 'Petitions in this category', 'sampreshan-child' ); ?></h2>
            <?php
            $q = new WP_Query( array(
                'post_type'      => 'petition',
                'post_status'    => 'publish',
                'posts_per_page' => 12,
                'paged'          => $paged,
                'tax_query'      => array(
                    array(
                        'taxonomy' => 'cause_category',
                        'field'    => 'slug',
                        'terms'    => $cause_slug,
                    ),
                ),
                'orderby'        => array( 'date' => 'DESC', 'ID' => 'DESC' ),
            ) );
            if ( $q->have_posts() ) : ?>
                <div class="sp-fu-petgrid" data-sp-infinite>
                    <?php while ( $q->have_posts() ) : $q->the_post(); ?>
                        <article class="sp-fu-pet">
                            <?php if ( has_post_thumbnail() ) : ?>
                                <a class="sp-fu-pet__media" href="<?php the_permalink(); ?>" aria-hidden="true" tabindex="-1">
                                    <?php the_post_thumbnail( 'medium', array( 'alt' => '', 'loading' => 'lazy' ) ); ?>
                                </a>
                            <?php endif; ?>
                            <div class="sp-fu-pet__body">
                                <h3 class="sp-fu-pet__title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>
                                <p><?php echo esc_html( wp_trim_words( get_the_excerpt(), 22 ) ); ?></p>
                                <p class="sp-fu-pet__by"><?php printf( esc_html__( 'Started by %s', 'sampreshan-child' ), esc_html( get_the_author() ) ); ?></p>
                            </div>
                        </article>
                    <?php endwhile; wp_reset_postdata(); ?>
                </div>
                <?php if ( $q->max_num_pages > 1 ) : ?>
                    <nav class="sp-users__pagination" aria-label="<?php esc_attr_e( 'Petition pages', 'sampreshan-child' ); ?>">
                        <?php echo paginate_links( array( 'total' => $q->max_num_pages, 'current' => $paged ) ); ?>
                    </nav>
                <?php endif; ?>
            <?php else : ?>
                <div class="sp-page__content">
                    <p><?php esc_html_e( 'No petitions have been published in this category yet.', 'sampreshan-child' ); ?>
                        <a href="<?php echo esc_url( home_url( '/petitions/' ) ); ?>"><?php esc_html_e( 'Browse all petitions', 'sampreshan-child' ); ?></a>
                    </p>
                </div>
            <?php endif; ?>
        </section>

        <section class="sp-page__card" aria-labelledby="sp-cause-call-h">
            <h2 class="sp-page__section-title" id="sp-cause-call-h"><?php sp_icon_e( 'shankh', 'sp-icon--md sp-icon--saffron', '' ); ?> <?php echo esc_html( $guide['heading'] ); ?></h2>
            <div class="sp-page__content">
                <p><?php echo esc_html( $guide['detail'] ); ?></p>
            </div>
            <a class="btn btn--primary" href="<?php echo esc_url( home_url( '/start-a-petition/' ) ); ?>">
                <?php sp_icon_e( 'plus', 'sp-icon--sm sp-icon--white', '' ); ?>
                <?php esc_html_e( 'Start a Petition', 'sampreshan-child' ); ?>
            </a>
        </section>
        <?php sp_research_credit(); ?>
    </div>
</main>
<?php get_footer(); ?>
