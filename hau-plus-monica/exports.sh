export APP_HAU_PLUS_MONICA_APP_KEY=$(derive_entropy "env-${app_entropy_identifier}-APP_KEY" | head -c32)
export APP_HAU_PLUS_MONICA_DB_PASSWORD=$(derive_entropy "env-${app_entropy_identifier}-DB_PASSWORD" | head -c32)
