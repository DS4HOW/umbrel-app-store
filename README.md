# Hau의 엄브럴 커뮤니티 앱 스토어

엄브럴(umbrelOS)에 추가해서 쓰는 개인용 커뮤니티 앱 스토어예요.

## 들어 있는 앱

- **Monica (hau-plus-monica):** [Monica](https://github.com/monicahq/monica) 4.1.2 공식 이미지에 한국어 번역과 분석 단말 화면(관계도, 사진 등록, 로컬 AI 명령창)을 끼워 넣은 앱이에요.

## 라이선스

Monica는 AGPL-3.0 라이선스예요. `hau-plus-monica/korean/` 안의 파일은 Monica 4.1.2의 번역 파일과 설정 파일을 바탕으로 만든 것이라 같은 AGPL-3.0을 따라요. `hau-plus-monica/hooks/analyst/`도 AGPL-3.0이고, 그 안의 글꼴(Orbit, Noto Sans KR)은 SIL OFL 1.1이에요.

엄브럴은 앱을 업데이트할 때 `docker-compose.yml`, `exports.sh`, `hooks`, `umbrel-app.yml`만 복사해요. 그래서 새 화면 파일은 `hooks/analyst/`에 있어요. `korean/`은 처음 설치할 때만 복사되니, 번역을 고치면 업데이트로는 반영되지 않아요.
