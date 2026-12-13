/**
 * 人の名前の出し方。
 * 利用を止めた担当者（交代・退職）は、記録（メッセージ・承認の履歴など）に名前を残し、
 * 横に「（退職）」と付ける。API は UserResource の deactivated で知らせる。
 */
export function personName(user, t, fallback = '') {
  if (!user?.name) return fallback
  return user.deactivated ? t('common.formerMember', { name: user.name }) : user.name
}
