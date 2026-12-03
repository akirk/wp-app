<?php

namespace WpApp;

if ( class_exists( 'WpApp\ReportingProfile' ) ) {
    return;
}

/** Explicit, per-person consent to a previewed public profile. */
class ReportingProfile {
    /** Snapshot the public fields of the current person, never login names or email addresses. */
    public static function candidate( $user ) {
        return [
            'name'       => mb_substr( sanitize_text_field( $user->display_name ), 0, 80 ),
            'avatar_url' => esc_url_raw( get_avatar_url( $user->ID, [ 'size' => 96 ] ), [ 'https', 'http' ] ),
            'site_url'   => esc_url_raw( home_url( '/' ), [ 'https', 'http' ] ),
        ];
    }

    /** Bind the visible preview to this person and this settings session. */
    public static function snapshot( $profile, $user_id ) {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport encoding for a signed preview, not executable code.
        $data = base64_encode(
            wp_json_encode(
                [
					'user'    => $user_id,
					'expires' => time() + DAY_IN_SECONDS,
					'profile' => $profile,
				]
            )
        );
        return $data . '.' . hash_hmac( 'sha256', $data, wp_salt( 'auth' ) );
    }

    /** Each administrator can consent for themselves; other people's consent remains independent. */
    public static function update_state( $state, $user_id, $enabled, $link, $snapshot ) {
        if ( ! $enabled ) {
            unset( $state['profiles'][ $user_id ] );
            return $state;
        }
        $parts = explode( '.', $snapshot, 2 );
        if ( count( $parts ) !== 2 || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
            return new \WP_Error( 'profile_preview', __( 'Please reload these settings and review your profile again.' ) );
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode only after verifying the preview signature.
        $data = json_decode( base64_decode( $parts[0], true ), true );
        if ( ! is_array( $data ) || $user_id !== ( $data['user'] ?? null ) || time() > ( $data['expires'] ?? 0 ) || empty( $data['profile']['name'] ) ) {
            return new \WP_Error( 'profile_preview', __( 'Please reload these settings and review your profile again.' ) );
        }
        if ( ! isset( $state['profiles'][ $user_id ] ) && count( $state['profiles'] ?? [] ) >= 20 ) {
            return new \WP_Error( 'profile_limit', __( 'This installation already shares 20 profiles.' ) );
        }
        $state['profiles'][ $user_id ] = [
            'id'         => $state['profiles'][ $user_id ]['id'] ?? wp_generate_uuid4(),
            'name'       => $data['profile']['name'],
            'avatar_url' => $data['profile']['avatar_url'],
            'site_url'   => $link ? $data['profile']['site_url'] : '',
        ];
        return $state;
    }

    public static function profiles( $state ) {
        $profiles = [];
        if ( ! Reporting::allowed() || empty( $state['enabled'] ) ) {
            return $profiles;
        }
        foreach ( $state['profiles'] ?? [] as $user_id => $profile ) {
            // Deleted accounts stop contributing, without replacing consented values from current account data.
            if ( ! get_userdata( $user_id ) ) {
                continue;
            }
            $profiles[] = [
                'id'         => $profile['id'],
                'name'       => $profile['name'],
                'avatar_url' => $profile['avatar_url'],
                'site_url'   => $profile['site_url'],
            ];
        }
        return $profiles;
    }

    public static function render_settings( $state ) {
        if ( ! Reporting::allowed() || ! function_exists( 'wp_get_current_user' ) ) {
            return;
        }
        $user = wp_get_current_user();
        if ( ! $user->ID ) {
            return;
        }
        $profile = self::candidate( $user );
        $saved   = $state['profiles'][ $user->ID ] ?? [];
        $site    = $profile['site_url'];
        ?>
        <div class="wp-app-reporting-profile" data-reporting-profile>
            <p><label><input type="checkbox" name="profile_enabled" value="1" data-profile-enabled <?php checked( ! empty( $saved ) ); ?>> <?php echo esc_html__( 'Allow wpapps.kirk.at to show my profile' ); ?></label></p>
            <input type="hidden" name="profile_snapshot" value="<?php echo esc_attr( self::snapshot( $profile, (int) $user->ID ) ); ?>">
            <fieldset data-profile-fields <?php echo empty( $saved ) ? 'hidden' : ''; ?>>
                <p><?php echo esc_html__( 'Preview of what will be submitted when you save:' ); ?></p>
                <p class="description"><?php echo esc_html__( 'Profiles are shared only while installation reporting above is enabled.' ); ?></p>
                <div class="wp-app-profile-card">
                    <?php if ( $profile['avatar_url'] ) : ?>
                        <img src="<?php echo esc_url( $profile['avatar_url'] ); ?>" alt="" width="48" height="48" loading="lazy" referrerpolicy="no-referrer">
                    <?php else : ?>
                        <span class="wp-app-profile-initial" aria-hidden="true"><?php echo esc_html( mb_substr( $profile['name'], 0, 1 ) ); ?></span>
                    <?php endif; ?>
                    <div>
                        <strong data-profile-name><?php echo esc_html( $profile['name'] ); ?></strong>
                        <a data-profile-link href="<?php echo esc_url( $site ); ?>" hidden><?php echo esc_html( $profile['name'] ); ?></a>
                        <p data-profile-site hidden><?php echo esc_html( $site ); ?></p>
                        <p data-profile-no-site><?php echo esc_html__( 'No site link will be submitted.' ); ?></p>
                    </div>
                </div>
                <p><label><input type="checkbox" name="profile_link" value="1" data-profile-link-choice <?php checked( ! empty( $saved['site_url'] ) ); ?>> <?php echo esc_html__( 'Link my profile to this site' ); ?></label></p>
                <details class="wp-app-reporting-details">
                    <summary><?php echo esc_html__( 'Avatar image address being submitted' ); ?></summary>
                    <p class="wp-app-profile-address"><?php echo esc_html( $profile['avatar_url'] ); ?></p>
                </details>
                <p class="description"><?php echo esc_html__( 'Only this display name, avatar image address, and optional site link are submitted. Your avatar may be hosted by Gravatar. Your profile may appear alongside apps reported by this site. Profiles are reviewed and may be hidden or removed; submitting does not guarantee a listing.' ); ?></p>
                <p class="description"><?php echo esc_html__( 'Other administrators can opt in for themselves. Turning off installation reporting withdraws all profiles shared by this installation.' ); ?></p>
            </fieldset>
        </div>
        <?php
    }
}
